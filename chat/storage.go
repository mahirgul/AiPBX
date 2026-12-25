package main

import (
	"context"
	"crypto/rand"
	"database/sql"
	"encoding/hex"
	"errors"
	"fmt"
	"hash/fnv"
	"io"
	"log"
	"os"
	"path"
	"path/filepath"
	"strings"
	"sync"
	"syscall"
	"time"
)

// Where chat files (attachments, thumbnails, group pictures) are kept.
//
// The local folder (CHAT_UPLOAD_DIR, /var/lib/aipbx/chat_files) is the
// default. Admin → File storage can switch to an S3-compatible bucket; the
// settings live in sys_settings (storage_*) and are re-read every few seconds,
// so a change applies without restarting the service. Downloads always go
// through /chat/media, so the access check stays the same; a file that is not
// in the bucket yet (uploaded before the switch, not moved) is still served
// from the local folder.

var ErrNotFound = errors.New("file not found")

// Store keeps files under keys like "images/<name>".
type Store interface {
	Name() string
	Put(ctx context.Context, key string, r io.Reader, size int64, contentType string) error
	Get(ctx context.Context, key string) (io.ReadCloser, int64, error)
	Size(ctx context.Context, key string) (int64, error)
	Delete(ctx context.Context, key string) error
}

// mediaDirs are the only top-level folders a key may use.
var mediaDirs = map[string]bool{"images": true, "thumbs": true, "docs": true, "avatars": true}

// validMediaKey: "<dir>/<name>" with a known dir and a plain file name.
func validMediaKey(key string) bool {
	dir, name := path.Split(key)
	dir = strings.TrimSuffix(dir, "/")
	return mediaDirs[dir] && name != "" && name != "." && name != ".." &&
		!strings.ContainsAny(name, `/\`) && !strings.HasPrefix(name, ".")
}

// ---------------------------------------------------------------- local disk

type LocalStore struct{ dir string }

func (l *LocalStore) Name() string { return "local" }

func (l *LocalStore) Put(ctx context.Context, key string, r io.Reader, _ int64, _ string) error {
	if !validMediaKey(key) {
		return errors.New("invalid media key")
	}
	if err := ctx.Err(); err != nil {
		return err
	}
	dir, _ := path.Split(key)
	dir = strings.TrimSuffix(dir, "/")
	if err := os.MkdirAll(filepath.Join(l.dir, dir), 0750); err != nil {
		return err
	}
	root, err := os.OpenRoot(l.dir)
	if err != nil {
		return err
	}
	defer root.Close()

	var rnd [8]byte
	if _, err := rand.Read(rnd[:]); err != nil {
		return err
	}
	tmpKey := dir + "/.tmp-" + hex.EncodeToString(rnd[:])
	f, err := root.OpenFile(tmpKey, os.O_WRONLY|os.O_CREATE|os.O_EXCL|syscall.O_NOFOLLOW, 0640)
	if err != nil {
		return err
	}
	if _, err := io.Copy(f, r); err != nil {
		_ = f.Close()
		_ = root.Remove(tmpKey)
		return err
	}
	if err := f.Close(); err != nil {
		_ = root.Remove(tmpKey)
		return err
	}
	if err := root.Rename(tmpKey, key); err != nil {
		_ = root.Remove(tmpKey)
		return err
	}
	return nil
}

// openRegular confines path resolution beneath l.dir via os.OpenRoot and
// rejects both escaping and intra-root symlinks (Lstat + Open + os.SameFile).
func (l *LocalStore) openRegular(key string) (*os.File, os.FileInfo, error) {
	if !validMediaKey(key) {
		return nil, nil, ErrNotFound
	}
	root, err := os.OpenRoot(l.dir)
	if os.IsNotExist(err) {
		return nil, nil, ErrNotFound
	}
	if err != nil {
		return nil, nil, err
	}
	defer root.Close()

	lst, err := root.Lstat(key)
	if os.IsNotExist(err) {
		return nil, nil, ErrNotFound
	}
	if err != nil {
		return nil, nil, err
	}
	if !lst.Mode().IsRegular() {
		return nil, nil, ErrNotFound
	}
	f, err := root.Open(key)
	if os.IsNotExist(err) {
		return nil, nil, ErrNotFound
	}
	if err != nil {
		return nil, nil, err
	}
	fst, err := f.Stat()
	if err != nil || !fst.Mode().IsRegular() || !os.SameFile(lst, fst) {
		_ = f.Close()
		return nil, nil, ErrNotFound
	}
	return f, fst, nil
}

func (l *LocalStore) Get(_ context.Context, key string) (io.ReadCloser, int64, error) {
	f, st, err := l.openRegular(key)
	if err != nil {
		return nil, 0, err
	}
	return f, st.Size(), nil
}

func (l *LocalStore) Size(_ context.Context, key string) (int64, error) {
	if !validMediaKey(key) {
		return 0, ErrNotFound
	}
	root, err := os.OpenRoot(l.dir)
	if os.IsNotExist(err) {
		return 0, ErrNotFound
	}
	if err != nil {
		return 0, err
	}
	defer root.Close()

	st, err := root.Lstat(key)
	if os.IsNotExist(err) {
		return 0, ErrNotFound
	}
	if err != nil {
		return 0, err
	}
	if !st.Mode().IsRegular() {
		return 0, ErrNotFound
	}
	return st.Size(), nil
}

func (l *LocalStore) Delete(_ context.Context, key string) error {
	if !validMediaKey(key) {
		return errors.New("invalid media key")
	}
	root, err := os.OpenRoot(l.dir)
	if os.IsNotExist(err) {
		return nil
	}
	if err != nil {
		return err
	}
	defer root.Close()

	if err := root.Remove(key); err != nil && !os.IsNotExist(err) {
		return err
	}
	return nil
}

// deleteIfSameFile removes key only if the current path on disk still refers
// to the same inode as orig (guards migration against replacing/removing a file
// concurrently recreated or deleted).
func (l *LocalStore) deleteIfSameFile(key string, orig os.FileInfo) (bool, error) {
	if !validMediaKey(key) {
		return false, errors.New("invalid media key")
	}
	root, err := os.OpenRoot(l.dir)
	if os.IsNotExist(err) {
		return false, nil
	}
	if err != nil {
		return false, err
	}
	defer root.Close()

	if orig != nil {
		cur, err := root.Lstat(key)
		if os.IsNotExist(err) {
			return false, nil
		}
		if err != nil {
			return false, err
		}
		if !os.SameFile(orig, cur) {
			return false, nil
		}
	}
	if err := root.Remove(key); err != nil {
		if os.IsNotExist(err) {
			return false, nil
		}
		return false, err
	}
	return true, nil
}

// ---------------------------------------------------------------- settings

// sys_settings keys written by web/src/services/FileStorageService.php.
var storageSettingKeys = []string{
	"storage_backend", "storage_s3_endpoint", "storage_s3_region", "storage_s3_bucket",
	"storage_s3_prefix", "storage_s3_access_key", "storage_s3_secret_key", "storage_s3_path_style",
}

const storageSettingsTTL = 10 * time.Second

type Storage struct {
	Local  *LocalStore
	envKey string // AIPBX_SETTINGS_KEY
	// loadSettings reads the storage_* settings (replaced in tests).
	loadSettings func() (map[string]string, error)

	loadMu   sync.Mutex // serializes DB settings refreshes outside mu
	mu       sync.Mutex
	primary  Store
	fallback Store
	loadedAt time.Time
	lastSig  string

	keyLocks [64]sync.Mutex // striped per-key locks shared by migration and Remove

	migMu     sync.Mutex
	migCancel context.CancelFunc
	migWG     sync.WaitGroup
	migration migrationState
}

func NewStorage(uploadDir, envKey string) *Storage {
	return &Storage{Local: &LocalStore{dir: uploadDir}, envKey: envKey, loadSettings: loadStorageSettings}
}

func (st *Storage) keyLock(key string) *sync.Mutex {
	h := fnv.New32a()
	_, _ = h.Write([]byte(key))
	return &st.keyLocks[h.Sum32()%uint32(len(st.keyLocks))]
}

func (st *Storage) invalidateCache() {
	st.mu.Lock()
	st.loadedAt = time.Time{}
	st.mu.Unlock()
}

func loadStorageSettings() (map[string]string, error) {
	out := map[string]string{}
	if db == nil {
		return out, nil
	}
	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	q := "SELECT setting_key, setting_value FROM v_chat_settings WHERE setting_key IN (?" + strings.Repeat(",?", len(storageSettingKeys)-1) + ")"
	args := make([]interface{}, len(storageSettingKeys))
	for i, k := range storageSettingKeys {
		args[i] = k
	}
	rows, err := db.QueryContext(ctx, q, args...)
	if err != nil {
		return nil, err
	}
	defer rows.Close()
	for rows.Next() {
		var k string
		var v sql.NullString
		if err := rows.Scan(&k, &v); err != nil {
			return nil, err
		}
		out[k] = v.String
	}
	return out, rows.Err()
}

// s3ConfigFromSettings builds the bucket settings (the secret decrypted).
func s3ConfigFromSettings(set map[string]string, envKey string) S3Config {
	return S3Config{
		Endpoint:  set["storage_s3_endpoint"],
		Region:    set["storage_s3_region"],
		Bucket:    set["storage_s3_bucket"],
		Prefix:    set["storage_s3_prefix"],
		AccessKey: set["storage_s3_access_key"],
		SecretKey: openSecretWithContext(set["storage_s3_secret_key"], "sys_settings:storage_s3_secret_key", settingsKey(envKey)),
		PathStyle: set["storage_s3_path_style"] == "1",
	}
}

func settingsSignature(set map[string]string) string {
	var b strings.Builder
	for _, k := range storageSettingKeys {
		b.WriteString(k)
		b.WriteByte('=')
		b.WriteString(set[k])
		b.WriteByte('\x00')
	}
	return b.String()
}

// Primary is where new files go: the bucket when S3 is chosen and its
// settings are usable, otherwise the local folder.
func (st *Storage) Primary() Store {
	p, _ := st.stores()
	return p
}

// stores returns the primary store and the one older files may still be in:
// the local folder while S3 is in use (files from before the switch, not
// moved), or the bucket after switching back to the local disk (nil when
// there is no usable bucket).
func (st *Storage) stores() (Store, Store) {
	st.mu.Lock()
	if st.primary != nil && time.Since(st.loadedAt) < storageSettingsTTL {
		p, fb := st.primary, st.fallback
		st.mu.Unlock()
		return p, fb
	}
	st.mu.Unlock()

	// Serialize settings reloads outside st.mu so DB latency never blocks
	// concurrent requests reading cached stores.
	st.loadMu.Lock()
	defer st.loadMu.Unlock()

	st.mu.Lock()
	if st.primary != nil && time.Since(st.loadedAt) < storageSettingsTTL {
		p, fb := st.primary, st.fallback
		st.mu.Unlock()
		return p, fb
	}
	loader := st.loadSettings
	envKey := st.envKey
	st.mu.Unlock()

	set, err := loader()

	st.mu.Lock()
	st.loadedAt = time.Now()
	if err != nil {
		// Keep what worked last; the database may be restarting.
		if st.primary == nil {
			st.primary = st.Local
		}
		p, fb := st.primary, st.fallback
		st.mu.Unlock()
		return p, fb
	}

	sig := settingsSignature(set)
	if st.primary != nil && sig == st.lastSig {
		p, fb := st.primary, st.fallback
		st.mu.Unlock()
		return p, fb
	}

	oldPrimary, oldFallback := st.primary, st.fallback
	st.lastSig = sig
	newPrimary, newFallback := Store(st.Local), Store(nil)

	var bucket Store
	if set["storage_s3_bucket"] != "" {
		s3, s3Err := NewS3Store(s3ConfigFromSettings(set, envKey))
		if s3Err == nil {
			bucket = s3
		} else if set["storage_backend"] == "s3" {
			log.Printf("[Storage] S3 is selected but not usable, keeping files on the local disk: %v", s3Err)
		}
	}
	if bucket != nil && set["storage_backend"] == "s3" {
		newPrimary, newFallback = bucket, st.Local
		log.Printf("[Storage] New chat files go to S3 bucket %q", set["storage_s3_bucket"])
	} else if bucket != nil {
		// Back on the local disk: files already in the bucket stay readable.
		newFallback = bucket
	}
	st.primary, st.fallback = newPrimary, newFallback
	st.mu.Unlock()

	// Cancel any in-flight migration if the primary destination changed so it
	// cannot keep moving local files into a stale bucket.
	if oldPrimary != nil && oldPrimary != newPrimary {
		st.cancelMigrationAsync()
	}
	for _, old := range []Store{oldPrimary, oldFallback} {
		if s3, ok := old.(*S3Store); ok && old != newPrimary && old != newFallback {
			s3.CloseIdleConnections()
		}
	}
	return newPrimary, newFallback
}

// cancelMigrationAsync signals an active migration to stop without blocking.
func (st *Storage) cancelMigrationAsync() {
	st.migMu.Lock()
	cancel := st.migCancel
	st.migMu.Unlock()
	if cancel != nil {
		cancel()
	}
}

// CancelMigration stops any active background migration and waits for it to
// finish cleanly during service shutdown.
func (st *Storage) CancelMigration() {
	st.cancelMigrationAsync()
	st.migWG.Wait()
}

// Open returns the file from the primary store, else from the fallback one.
func (st *Storage) Open(ctx context.Context, key string) (io.ReadCloser, int64, error) {
	if !validMediaKey(key) {
		return nil, 0, ErrNotFound
	}
	p, fb := st.stores()
	rc, size, err := p.Get(ctx, key)
	if errors.Is(err, ErrNotFound) && fb != nil {
		return fb.Get(ctx, key)
	}
	return rc, size, err
}

// Remove deletes the keys wherever they are (local folder first, then bucket)
// under per-key locking so concurrent S3 migrations can never resurrect a
// deleted attachment.
func (st *Storage) Remove(ctx context.Context, keys []string) {
	if len(keys) == 0 {
		return
	}
	p, fb := st.stores()
	ordered := make([]Store, 0, 2)
	for _, store := range []Store{p, fb} {
		if store == Store(st.Local) {
			ordered = append(ordered, store)
		}
	}
	for _, store := range []Store{p, fb} {
		if store != nil && store != Store(st.Local) {
			ordered = append(ordered, store)
		}
	}

	rctx, cancel := context.WithTimeout(ctx, 15*time.Second)
	defer cancel()

	for _, k := range keys {
		if !validMediaKey(k) {
			continue
		}
		lk := st.keyLock(k)
		lk.Lock()
		for _, store := range ordered {
			if err := store.Delete(rctx, k); err != nil {
				log.Printf("[Storage] Could not remove %s (%s): %v", k, store.Name(), err)
			}
		}
		lk.Unlock()
	}
}

// fmtString is kept only to avoid accidental unused import if needed elsewhere.
var _ = fmt.Sprintf
