package main

import (
	"bytes"
	"context"
	"crypto/tls"
	"encoding/json"
	"io"
	"log"
	"net/http"
	"net/netip"
	"net/url"
	"os"
	"strings"
	"sync"
	"time"
)

// Push notifications are dispatched to the local portal's /api/internal_dispatch.php
// over loopback HTTPS with an HMAC-SHA256 X-AiPBX-Internal header.
//
// Why HTTP instead of exec("php bin/send_chat_push.php ..."):
//  1. aipbx-chat.service runs under systemd InaccessiblePaths=-/etc/ai-pbx.env
//     with a least-privilege aipbx_chat DB user, so a child PHP process could
//     not access portal DB credentials or push keys.
//  2. Passing plaintext chat titles/bodies via CLI argv leaks message previews
//     into /proc/<pid>/cmdline and breaks on NUL bytes (EINVAL).
//  3. A fixed 8-worker pool with a reused loopback HTTP transport avoids per-push
//     PHP interpreter forks and DB connection storms.
const (
	pushWorkers              = 8
	pushQueueSize            = 4096
	pushTimeout              = 10 * time.Second
	defaultPushDispatchURL   = "https://127.0.0.1/api/internal_dispatch.php"
	maxPushDispatchRespBytes = 4096
)

type pushJob struct {
	toExt, title, body, action string
	extra                      map[string]string
}

var (
	pushMu        sync.RWMutex
	pushSecret    string
	pushQueue     = make(chan pushJob, pushQueueSize)
	pushStartOnce sync.Once
	pushStopOnce  sync.Once
	pushStopCh    = make(chan struct{})
	pushWG        sync.WaitGroup
	pushClient    = &http.Client{
		Timeout: pushTimeout,
		CheckRedirect: func(*http.Request, []*http.Request) error {
			return http.ErrUseLastResponse
		},
		Transport: &http.Transport{
			Proxy:                 nil,
			TLSHandshakeTimeout:   5 * time.Second,
			ResponseHeaderTimeout: 8 * time.Second,
			IdleConnTimeout:       60 * time.Second,
			MaxIdleConnsPerHost:   pushWorkers,
			// The portal certificate is issued for PORTAL_DOMAIN, not 127.0.0.1;
			// authentication is enforced by loopback + X-AiPBX-Internal HMAC.
			// Advertise http/1.1 via ALPN so nginx stream ssl_preread routes the
			// connection to Apache (127.0.0.1:8443) rather than TURNS (empty ALPN).
			TLSClientConfig: &tls.Config{
				InsecureSkipVerify: true,
				MinVersion:         tls.VersionTLS12,
				NextProtos:         []string{"http/1.1"},
			},
		},
	}
)

// setPushSecret configures the HMAC secret used to sign loopback push requests.
func setPushSecret(secret string) {
	pushMu.Lock()
	pushSecret = secret
	pushMu.Unlock()
}

func getPushSecret() string {
	pushMu.RLock()
	s := pushSecret
	pushMu.RUnlock()
	return s
}

func pushDispatchURL() string {
	if raw := strings.TrimSpace(os.Getenv("CHAT_INTERNAL_DISPATCH_URL")); raw != "" {
		if u, err := url.Parse(raw); err == nil && (u.Scheme == "https" || u.Scheme == "http") && u.User == nil {
			h := strings.ToLower(u.Hostname())
			if h == "localhost" {
				return raw
			}
			if ip, err := netip.ParseAddr(h); err == nil && ip.Unmap().IsLoopback() {
				return raw
			}
		}
		log.Printf("[FCM] Ignoring non-loopback CHAT_INTERNAL_DISPATCH_URL")
	}
	return defaultPushDispatchURL
}

func stripNUL(s string) string {
	if strings.IndexByte(s, 0) < 0 {
		return s
	}
	return strings.ReplaceAll(s, "\x00", "")
}

// TriggerFcmPush queues a push notification for one extension.
func TriggerFcmPush(toExt, title, body, action string, extra map[string]string) {
	pushStartOnce.Do(func() {
		for i := 0; i < pushWorkers; i++ {
			pushWG.Add(1)
			goSafe("pushWorker", func() {
				defer pushWG.Done()
				pushWorker()
			})
		}
	})
	cleanExtra := make(map[string]string, len(extra))
	for k, v := range extra {
		cleanExtra[stripNUL(k)] = stripNUL(v)
	}
	job := pushJob{
		toExt:  stripNUL(toExt),
		title:  stripNUL(title),
		body:   stripNUL(body),
		action: stripNUL(action),
		extra:  cleanExtra,
	}
	select {
	case <-pushStopCh:
		return
	default:
	}
	select {
	case pushQueue <- job:
	default:
		log.Printf("[FCM] Push queue full, dropped push for ext %s", job.toExt)
	}
}

// stopPushWorkers signals workers to drain/exit and waits up to ctx deadline.
func stopPushWorkers(ctx context.Context) {
	pushStopOnce.Do(func() {
		close(pushStopCh)
	})
	done := make(chan struct{})
	go func() {
		pushWG.Wait()
		close(done)
	}()
	select {
	case <-done:
	case <-ctx.Done():
	}
}

func pushWorker() {
	for {
		select {
		case <-pushStopCh:
			return
		case job := <-pushQueue:
			runPush(job)
		}
	}
}

func buildPushDispatchPayload(job pushJob) ([]byte, error) {
	data := make(map[string]string, len(job.extra)+3)
	for k, v := range job.extra {
		data[k] = v
	}
	data["action"] = job.action
	data["title"] = job.title
	data["body"] = job.body
	envelope := map[string]interface{}{
		"action": "push",
		"payload": map[string]interface{}{
			"ext":  job.toExt,
			"data": data,
		},
	}
	return json.Marshal(envelope)
}

func runPush(job pushJob) {
	secret := getPushSecret()
	if secret == "" {
		return
	}
	payloadBytes, err := buildPushDispatchPayload(job)
	if err != nil {
		log.Printf("[FCM] Push marshal error for ext %s: %v", job.toExt, err)
		return
	}
	ctx, cancel := context.WithTimeout(context.Background(), pushTimeout)
	defer cancel()

	req, err := http.NewRequestWithContext(ctx, http.MethodPost, pushDispatchURL(), bytes.NewReader(payloadBytes))
	if err != nil {
		log.Printf("[FCM] Push request build error for ext %s: %v", job.toExt, err)
		return
	}
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("X-AiPBX-Internal", internalDispatchToken(secret))

	resp, err := pushClient.Do(req)
	if err != nil {
		log.Printf("[FCM] Push dispatch error for ext %s: %v", job.toExt, err)
		return
	}
	defer resp.Body.Close()
	_, _ = io.Copy(io.Discard, io.LimitReader(resp.Body, maxPushDispatchRespBytes))
	if resp.StatusCode != http.StatusOK {
		log.Printf("[FCM] Push dispatch failed for ext %s: HTTP %d", job.toExt, resp.StatusCode)
	}
}
