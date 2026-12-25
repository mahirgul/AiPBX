package main

import (
	"bytes"
	"context"
	"crypto/rand"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log"
	"net/http"
	"os"
	"path/filepath"
	"sort"
	"time"
)

// Internal endpoints for Admin → File storage (web/src/services/
// FileStorageService.php): a connection test with the settings being entered,
// and the one-time move of the files already on the local disk into the
// bucket. They answer only direct local calls from PHP that carry the
// internal token (an HMAC of the chat secret); requests through the Apache
// proxy are refused.

func (s *Server) internalStorageAllowed(w http.ResponseWriter, r *http.Request) bool {
	if !s.internalRequestAllowedForScope(r, "storage") {
		writeJSONError(w, http.StatusForbidden, "Access denied.")
		return false
	}
	return true
}

// POST /api/internal/storage/test — body: the S3 settings, secret in plain text.
func (s *Server) HandleStorageTest(w http.ResponseWriter, r *http.Request) {
	if !s.internalStorageAllowed(w, r) {
		return
	}
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "POST only.")
		return
	}
	r.Body = http.MaxBytesReader(w, r.Body, 16384)
	var in struct {
		Endpoint  string `json:"endpoint"`
		Region    string `json:"region"`
		Bucket    string `json:"bucket"`
		Prefix    string `json:"prefix"`
		AccessKey string `json:"access_key"`
		SecretKey string `json:"secret_key"`
		PathStyle bool   `json:"path_style"`
	}
	if err := json.NewDecoder(r.Body).Decode(&in); err != nil {
		writeJSONError(w, http.StatusBadRequest, "Invalid JSON.")
		return
	}
	store, err := NewS3Store(S3Config{
		Endpoint: in.Endpoint, Region: in.Region, Bucket: in.Bucket, Prefix: in.Prefix,
		AccessKey: in.AccessKey, SecretKey: in.SecretKey, PathStyle: in.PathStyle,
	})
	if err == nil {
		defer store.CloseIdleConnections()
		ctx, cancel := context.WithTimeout(r.Context(), 20*time.Second)
		defer cancel()
		err = testStore(ctx, store)
	}
	if err != nil {
		writeJSON(w, http.StatusOK, map[string]interface{}{"success": false, "error": err.Error()})
		return
	}
	writeJSON(w, http.StatusOK, map[string]interface{}{"success": true})
}

// testStore writes, reads back and deletes a small object.
func testStore(ctx context.Context, store Store) error {
	rnd := make([]byte, 8)
	if _, err := rand.Read(rnd); err != nil {
		return fmt.Errorf("random token: %w", err)
	}
	key := "aipbx-connection-test-" + hex.EncodeToString(rnd) + ".txt"
	body := []byte("AiPBX storage test " + time.Now().UTC().Format(time.RFC3339))
	if err := store.Put(ctx, key, bytes.NewReader(body), int64(len(body)), "text/plain"); err != nil {
		return fmt.Errorf("upload: %w", err)
	}
	rc, _, err := store.Get(ctx, key)
	if err != nil {
		return fmt.Errorf("download: %w", err)
	}
	got, err := io.ReadAll(io.LimitReader(rc, 4096))
	_ = rc.Close()
	if err != nil {
		return fmt.Errorf("download: %w", err)
	}
	if !bytes.Equal(got, body) {
		return errors.New("download: the file came back different")
	}
	if err := store.Delete(ctx, key); err != nil {
		return fmt.Errorf("delete: %w", err)
	}
	return nil
}

// ---------------------------------------------------------------- moving files

type migrationState struct {
	Running   bool   `json:"running"`
	Total     int    `json:"total"`
	Moved     int    `json:"moved"`
	Failed    int    `json:"failed"`
	Bytes     int64  `json:"bytes"`
	LastError string `json:"last_error"`
	Started   string `json:"started"`
	Finished  string `json:"finished"`
}

// localFiles lists the keys of the files in the local media folders.
func (st *Storage) localFiles() ([]string, error) {
	var keys []string
	for dir := range mediaDirs {
		entries, err := os.ReadDir(filepath.Join(st.Local.dir, dir))
		if os.IsNotExist(err) {
			continue
		}
		if err != nil {
			return nil, err
		}
		for _, e := range entries {
			if e.Type().IsRegular() && validMediaKey(dir+"/"+e.Name()) {
				keys = append(keys, dir+"/"+e.Name())
			}
		}
	}
	sort.Strings(keys)
	return keys, nil
}

// localFileCount counts regular media files without allocating/sorting a full key slice.
func (st *Storage) localFileCount() (int, error) {
	total := 0
	for dir := range mediaDirs {
		entries, err := os.ReadDir(filepath.Join(st.Local.dir, dir))
		if os.IsNotExist(err) {
			continue
		}
		if err != nil {
			return 0, err
		}
		for _, e := range entries {
			if e.Type().IsRegular() && validMediaKey(dir+"/"+e.Name()) {
				total++
			}
		}
	}
	return total, nil
}

// StartMigration moves the local files into the bucket in the background.
// Each file is removed from the disk only once the bucket holds it with the
// same size; a failed file stays on the disk (and is still served from there).
func (st *Storage) StartMigration() (migrationState, error) {
	st.invalidateCache()
	dst, _ := st.stores()
	if dst == Store(st.Local) {
		return st.Status(), errors.New("S3 storage is not active")
	}

	st.migMu.Lock()
	if st.migration.Running {
		state := st.migration
		st.migMu.Unlock()
		return state, nil
	}
	st.migMu.Unlock()

	keys, err := st.localFiles()
	if err != nil {
		return st.Status(), err
	}

	st.migMu.Lock()
	if st.migration.Running {
		state := st.migration
		st.migMu.Unlock()
		return state, nil
	}
	if cur := st.Primary(); cur != dst {
		state := st.migration
		st.migMu.Unlock()
		return state, errors.New("S3 storage changed during startup")
	}
	migCtx, cancel := context.WithCancel(context.Background())
	st.migCancel = cancel
	st.migration = migrationState{
		Running: true,
		Total:   len(keys),
		Started: time.Now().UTC().Format(time.RFC3339),
	}
	state := st.migration
	st.migWG.Add(1)
	st.migMu.Unlock()

	goSafe("storage.migrate", func() {
		defer st.migWG.Done()
		defer cancel()
		st.migrate(migCtx, dst, keys)
	})
	return state, nil
}

func (st *Storage) migrate(ctx context.Context, dst Store, keys []string) {
	for _, key := range keys {
		if ctx.Err() != nil {
			break
		}
		n, err := st.moveOne(ctx, dst, key)
		if errors.Is(err, context.Canceled) {
			break
		}
		st.migMu.Lock()
		if err != nil {
			st.migration.Failed++
			st.migration.LastError = key + ": " + err.Error()
		} else {
			st.migration.Moved++
			st.migration.Bytes += n
		}
		st.migMu.Unlock()
		if err != nil {
			log.Printf("[Storage] Could not move %s to S3: %v", key, err)
		}
	}
	st.migMu.Lock()
	st.migration.Running = false
	st.migration.Finished = time.Now().UTC().Format(time.RFC3339)
	st.migCancel = nil
	done := st.migration
	st.migMu.Unlock()
	log.Printf("[Storage] Moving files to S3 finished: %d moved, %d failed", done.Moved, done.Failed)
}

func (st *Storage) moveOne(ctx context.Context, dst Store, key string) (int64, error) {
	lk := st.keyLock(key)
	lk.Lock()
	defer lk.Unlock()

	if err := ctx.Err(); err != nil {
		return 0, err
	}
	f, size, err := st.Local.Get(ctx, key)
	if errors.Is(err, ErrNotFound) {
		return 0, nil // deleted meanwhile
	}
	if err != nil {
		return 0, err
	}
	var origFI os.FileInfo
	if of, ok := f.(*os.File); ok {
		origFI, _ = of.Stat()
	}
	defer f.Close()

	sctx, scancel := context.WithTimeout(ctx, 30*time.Second)
	have, sizeErr := dst.Size(sctx, key)
	scancel()
	if sizeErr != nil || have != size {
		pctx, pcancel := context.WithTimeout(ctx, 10*time.Minute)
		putErr := dst.Put(pctx, key, f, size, "")
		pcancel()
		if putErr != nil {
			return 0, putErr
		}
		vctx, vcancel := context.WithTimeout(ctx, 30*time.Second)
		have, sizeErr = dst.Size(vctx, key)
		vcancel()
		if sizeErr != nil || have != size {
			return 0, fmt.Errorf("size check after upload failed (%d bytes on disk)", size)
		}
	}
	_ = f.Close()

	if err := ctx.Err(); err != nil {
		return 0, err
	}
	removed, err := st.Local.deleteIfSameFile(key, origFI)
	if err != nil {
		return 0, err
	}
	if !removed {
		return 0, nil
	}
	return size, nil
}

func (st *Storage) Status() migrationState {
	st.migMu.Lock()
	defer st.migMu.Unlock()
	return st.migration
}

// POST /api/internal/storage/migrate starts the move; GET .../status reads it.
func (s *Server) HandleStorageMigrate(w http.ResponseWriter, r *http.Request) {
	if !s.internalStorageAllowed(w, r) {
		return
	}
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "POST only.")
		return
	}
	state, err := s.files().StartMigration()
	if err != nil {
		writeJSON(w, http.StatusOK, map[string]interface{}{"success": false, "error": err.Error(), "migration": state})
		return
	}
	writeJSON(w, http.StatusOK, map[string]interface{}{"success": true, "migration": state})
}

func (s *Server) HandleStorageStatus(w http.ResponseWriter, r *http.Request) {
	if !s.internalStorageAllowed(w, r) {
		return
	}
	if r.Method != http.MethodGet && r.Method != http.MethodHead {
		writeJSONError(w, http.StatusMethodNotAllowed, "GET only.")
		return
	}
	files := s.files()
	files.invalidateCache()
	localCount, _ := files.localFileCount()
	writeJSON(w, http.StatusOK, map[string]interface{}{
		"success":     true,
		"backend":     files.Primary().Name(),
		"local_files": localCount,
		"migration":   files.Status(),
	})
}
