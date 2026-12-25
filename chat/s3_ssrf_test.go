package main

import (
	"net/http"
	"testing"
)

func TestNewS3StoreRejectsSsrfEndpointsAndDisablesProxyAndRedirects(t *testing.T) {
	prev := allowLoopbackS3ForTests
	allowLoopbackS3ForTests = false
	defer func() { allowLoopbackS3ForTests = prev }()

	blocked := []string{
		"http://127.0.0.1:9000",
		"http://[::1]:9000",
		"http://localhost:9000",
		"http://sub.localhost:9000",
		"http://169.254.169.254",
		"http://metadata.google.internal",
		"http://metadata.goog",
		"http://[fd00:ec2::254]",
		"http://0.0.0.0:9000",
		"http://100.64.0.1:9000",
		"http://[fe80::1]:9000",
	}
	for _, ep := range blocked {
		_, err := NewS3Store(S3Config{
			Endpoint:  ep,
			Region:    "us-east-1",
			Bucket:    "b",
			AccessKey: "ak",
			SecretKey: "sk",
		})
		if err == nil {
			t.Fatalf("expected NewS3Store to reject SSRF endpoint %q", ep)
		}
	}

	// Legitimate LAN MinIO and AWS S3 endpoints must be accepted with proxy & redirects disabled.
	for _, ep := range []string{"https://192.168.1.50:9000", "https://s3.eu-central-1.amazonaws.com"} {
		store, err := NewS3Store(S3Config{
			Endpoint:  ep,
			Region:    "eu-central-1",
			Bucket:    "aipbx-archive",
			AccessKey: "ak",
			SecretKey: "sk",
		})
		if err != nil {
			t.Fatalf("expected NewS3Store to accept %q, got %v", ep, err)
		}
		if store.client.CheckRedirect == nil {
			t.Fatalf("expected CheckRedirect to be configured for %q", ep)
		}
		if err := store.client.CheckRedirect(&http.Request{}, nil); err != http.ErrUseLastResponse {
			t.Fatalf("expected ErrUseLastResponse redirect policy, got %v", err)
		}
		tr, ok := store.client.Transport.(*http.Transport)
		if !ok || tr.Proxy != nil {
			t.Fatalf("expected S3 transport Proxy to be nil for %q", ep)
		}
	}
}
