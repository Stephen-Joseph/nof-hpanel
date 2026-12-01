package actions

import (
	"context"
	"fmt"
	"os"
	"os/user"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"sync"
)

// actionFS abstracts filesystem and ownership operations for testability while
// executing real OS operations in production via osActionFS.
type actionFS interface {
	Stat(path string) (os.FileInfo, error)
	Lstat(path string) (os.FileInfo, error)
	MkdirAll(path string, perm os.FileMode) error
	Chmod(path string, mode os.FileMode) error
	Chown(path string, uid, gid int) error
	CreateEmptyIfMissing(path string, perm os.FileMode) error
	Walk(root string, fn filepath.WalkFunc) error
	LookupUser(username string) (uid, gid int, ok bool, err error)
	FileOwner(info os.FileInfo) (uid, gid int, ok bool)
}

// osActionFS implements actionFS against the host operating system.
type osActionFS struct{}

func (osActionFS) Stat(path string) (os.FileInfo, error)  { return os.Stat(path) }
func (osActionFS) Lstat(path string) (os.FileInfo, error) { return os.Lstat(path) }
func (osActionFS) MkdirAll(path string, perm os.FileMode) error {
	return os.MkdirAll(path, perm)
}
func (osActionFS) Chmod(path string, mode os.FileMode) error { return os.Chmod(path, mode) }
func (osActionFS) Chown(path string, uid, gid int) error     { return os.Chown(path, uid, gid) }
func (osActionFS) Walk(root string, fn filepath.WalkFunc) error {
	return filepath.Walk(root, fn)
}

func (osActionFS) CreateEmptyIfMissing(path string, perm os.FileMode) error {
	f, err := os.OpenFile(path, os.O_CREATE|os.O_WRONLY|os.O_APPEND, perm)
	if err != nil {
		return err
	}
	return f.Close()
}

func (osActionFS) LookupUser(username string) (int, int, bool, error) {
	u, err := user.Lookup(username)
	if err != nil {
		return 0, 0, false, err
	}
	uid, err := strconv.Atoi(u.Uid)
	if err != nil {
		return 0, 0, false, fmt.Errorf("parsing uid for %s: %w", username, err)
	}
	gid, err := strconv.Atoi(u.Gid)
	if err != nil {
		return 0, 0, false, fmt.Errorf("parsing gid for %s: %w", username, err)
	}
	return uid, gid, true, nil
}

func (osActionFS) FileOwner(info os.FileInfo) (int, int, bool) {
	return extractFileOwner(info)
}

// trackedFileInfo wraps os.FileInfo with virtual ownership metadata for unit tests
// running on temp directories without root/passwd users.
type trackedFileInfo struct {
	os.FileInfo
	uid int
	gid int
}

type uidGid struct {
	uid int
	gid int
}

// trackedDiskFS executes real disk operations in test temp directories while
// tracking virtual POSIX ownership (uid/gid) across MkdirAll/Chown/Stat.
type trackedDiskFS struct {
	mu      sync.Mutex
	users   map[string]uidGid
	owners  map[string]uidGid
	nextUID int
}

func newTestTrackedFS() *trackedDiskFS {
	return &trackedDiskFS{
		users: map[string]uidGid{
			"root": {uid: 0, gid: 0},
		},
		owners:  make(map[string]uidGid),
		nextUID: 10001,
	}
}

func (f *trackedDiskFS) ensureUserEntryLocked(username string) (uidGid, bool) {
	if ug, ok := f.users[username]; ok {
		return ug, true
	}
	if username == "root" {
		ug := uidGid{uid: 0, gid: 0}
		f.users[username] = ug
		return ug, true
	}
	if ValidateLinuxUsername(username) != nil {
		return uidGid{}, false
	}
	ug := uidGid{uid: f.nextUID, gid: f.nextUID}
	f.nextUID++
	f.users[username] = ug
	return ug, true
}

func (f *trackedDiskFS) ownerForLocked(path string) uidGid {
	clean := filepath.Clean(path)
	if ug, ok := f.owners[clean]; ok {
		return ug
	}
	return uidGid{uid: 0, gid: 0}
}

func (f *trackedDiskFS) SetOwner(path string, uid, gid int) {
	f.mu.Lock()
	defer f.mu.Unlock()
	f.owners[filepath.Clean(path)] = uidGid{uid: uid, gid: gid}
}

func (f *trackedDiskFS) wrapInfo(path string, fi os.FileInfo) os.FileInfo {
	f.mu.Lock()
	defer f.mu.Unlock()
	ug := f.ownerForLocked(path)
	return &trackedFileInfo{FileInfo: fi, uid: ug.uid, gid: ug.gid}
}

func (f *trackedDiskFS) Stat(path string) (os.FileInfo, error) {
	fi, err := os.Stat(path)
	if err != nil {
		return nil, err
	}
	return f.wrapInfo(path, fi), nil
}

func (f *trackedDiskFS) Lstat(path string) (os.FileInfo, error) {
	fi, err := os.Lstat(path)
	if err != nil {
		return nil, err
	}
	return f.wrapInfo(path, fi), nil
}

func (f *trackedDiskFS) MkdirAll(path string, perm os.FileMode) error {
	clean := filepath.Clean(path)
	var toInit []string
	cur := clean
	for {
		if _, err := os.Stat(cur); err == nil {
			break
		}
		toInit = append(toInit, cur)
		parent := filepath.Dir(cur)
		if parent == cur {
			break
		}
		cur = parent
	}
	if err := os.MkdirAll(clean, perm); err != nil {
		return err
	}
	f.mu.Lock()
	for _, p := range toInit {
		if _, exists := f.owners[p]; !exists {
			f.owners[p] = uidGid{uid: 0, gid: 0}
		}
	}
	f.mu.Unlock()
	return nil
}

func (f *trackedDiskFS) Chmod(path string, mode os.FileMode) error {
	return os.Chmod(path, mode)
}

func (f *trackedDiskFS) Chown(path string, uid, gid int) error {
	if _, err := os.Stat(path); err != nil {
		return err
	}
	f.mu.Lock()
	f.owners[filepath.Clean(path)] = uidGid{uid: uid, gid: gid}
	f.mu.Unlock()
	return nil
}

func (f *trackedDiskFS) CreateEmptyIfMissing(path string, perm os.FileMode) error {
	clean := filepath.Clean(path)
	_, statErr := os.Stat(clean)
	file, err := os.OpenFile(clean, os.O_CREATE|os.O_WRONLY|os.O_APPEND, perm)
	if err != nil {
		return err
	}
	if err := file.Close(); err != nil {
		return err
	}
	if os.IsNotExist(statErr) {
		f.mu.Lock()
		if _, exists := f.owners[clean]; !exists {
			f.owners[clean] = uidGid{uid: 0, gid: 0}
		}
		f.mu.Unlock()
	}
	return nil
}

func (f *trackedDiskFS) Walk(root string, fn filepath.WalkFunc) error {
	return filepath.Walk(root, func(path string, info os.FileInfo, walkErr error) error {
		if walkErr != nil {
			return fn(path, info, walkErr)
		}
		return fn(path, f.wrapInfo(path, info), nil)
	})
}

func (f *trackedDiskFS) LookupUser(username string) (int, int, bool, error) {
	f.mu.Lock()
	defer f.mu.Unlock()
	ug, ok := f.ensureUserEntryLocked(username)
	if !ok {
		return 0, 0, false, fmt.Errorf("user: unknown user %s", username)
	}
	return ug.uid, ug.gid, true, nil
}

func (f *trackedDiskFS) FileOwner(info os.FileInfo) (int, int, bool) {
	if tf, ok := info.(*trackedFileInfo); ok {
		return tf.uid, tf.gid, true
	}
	return extractFileOwner(info)
}

var (
	nginxMissingFileRegex = regexp.MustCompile(`open\(\)\s+"([^"]+)"\s+failed\s+\(2:\s+No such file or directory\)`)
	vhostHomeUserRegex    = regexp.MustCompile(`/home/([a-z][a-z0-9]{2,15})(?:/logs/|/public_html\b|/)`)
	vhostFpmUserRegex     = regexp.MustCompile(`/run/php/php[0-9.]+-fpm-([a-z][a-z0-9]{2,15})\.sock`)
)

// applyOwnership sets ownership of path to username:username using fs Chown (with optional
// executor chown command recording when executor is non-nil).
func applyOwnership(ctx context.Context, executor commandExecutor, fs actionFS, username, path string) error {
	if fs == nil {
		fs = osActionFS{}
	}
	if executor != nil {
		if err := executor.Run(ctx, "chown", fmt.Sprintf("%s:%s", username, username), path); err != nil {
			return fmt.Errorf("chown %s: %w", path, err)
		}
	}
	uid, gid, ok, err := fs.LookupUser(username)
	if err != nil {
		return fmt.Errorf("resolving user %s for %s: %w", username, path, err)
	}
	if ok {
		if err := fs.Chown(path, uid, gid); err != nil {
			return fmt.Errorf("chown %s: %w", path, err)
		}
	}
	return nil
}

// ensureAccountLogs ensures /home/<user>/logs (mode 0750, owner <user>:<user>) and empty
// access.log and error.log (mode 0640, owner <user>:<user>) exist idempotently.
func ensureAccountLogs(user string) error {
	return ensureAccountLogsInBase(context.Background(), nil, osActionFS{}, "/home", user)
}

func ensureAccountLogsInBase(ctx context.Context, executor commandExecutor, fs actionFS, homeBaseDir, username string) error {
	if fs == nil {
		fs = osActionFS{}
	}
	if homeBaseDir == "" {
		homeBaseDir = "/home"
	}

	if err := ValidateLinuxUsername(username); err != nil {
		badPath := filepath.Join(homeBaseDir, username, "logs")
		return fmt.Errorf("cannot prepare account logs at %s: %w", badPath, err)
	}

	userHome := filepath.Join(homeBaseDir, username)
	if lInfo, lErr := fs.Lstat(userHome); lErr == nil && lInfo.Mode()&os.ModeSymlink != 0 {
		return fmt.Errorf("refusing symlinked home directory %s", userHome)
	}

	logsDir := filepath.Join(userHome, "logs")
	if lInfo, lErr := fs.Lstat(logsDir); lErr == nil && lInfo.Mode()&os.ModeSymlink != 0 {
		return fmt.Errorf("refusing symlinked logs directory %s", logsDir)
	}

	if err := fs.MkdirAll(logsDir, 0750); err != nil {
		return fmt.Errorf("creating logs directory %s: %w", logsDir, err)
	}

	info, err := fs.Lstat(logsDir)
	if err != nil {
		return fmt.Errorf("verifying logs directory %s: %w", logsDir, err)
	}
	if info.Mode()&os.ModeSymlink != 0 {
		return fmt.Errorf("refusing symlinked logs directory %s", logsDir)
	}
	if !info.IsDir() {
		return fmt.Errorf("logs path %s exists and is not a directory", logsDir)
	}

	if err := fs.Chmod(logsDir, 0750); err != nil {
		return fmt.Errorf("setting mode 0750 on %s: %w", logsDir, err)
	}
	if err := applyOwnership(ctx, executor, fs, username, logsDir); err != nil {
		return fmt.Errorf("setting ownership on %s: %w", logsDir, err)
	}

	for _, name := range []string{"access.log", "error.log"} {
		logPath := filepath.Join(logsDir, name)
		if err := ensureSingleLogFile(ctx, executor, fs, username, logPath); err != nil {
			return err
		}
	}

	return nil
}

func ensureSingleLogFile(ctx context.Context, executor commandExecutor, fs actionFS, username, logPath string) error {
	if fs == nil {
		fs = osActionFS{}
	}
	if lInfo, lErr := fs.Lstat(logPath); lErr == nil && lInfo.Mode()&os.ModeSymlink != 0 {
		return fmt.Errorf("refusing symlinked log file %s", logPath)
	}
	if err := fs.CreateEmptyIfMissing(logPath, 0640); err != nil {
		return fmt.Errorf("creating log file %s: %w", logPath, err)
	}
	info, err := fs.Lstat(logPath)
	if err != nil {
		return fmt.Errorf("verifying log file %s: %w", logPath, err)
	}
	if info.Mode()&os.ModeSymlink != 0 {
		return fmt.Errorf("refusing symlinked log file %s", logPath)
	}
	if info.IsDir() {
		return fmt.Errorf("log path %s exists and is a directory", logPath)
	}
	if err := fs.Chmod(logPath, 0640); err != nil {
		return fmt.Errorf("setting mode 0640 on %s: %w", logPath, err)
	}
	if err := applyOwnership(ctx, executor, fs, username, logPath); err != nil {
		return fmt.Errorf("setting ownership on %s: %w", logPath, err)
	}
	return nil
}

// detectAccountUsernameFromVhost infers the owning Linux username from vhost directives when
// an action payload does not explicitly supply username.
func detectAccountUsernameFromVhost(content string) string {
	candidates := make(map[string]struct{})
	for _, m := range vhostHomeUserRegex.FindAllStringSubmatch(content, -1) {
		if len(m) > 1 && ValidateLinuxUsername(m[1]) == nil {
			candidates[m[1]] = struct{}{}
		}
	}
	for _, m := range vhostFpmUserRegex.FindAllStringSubmatch(content, -1) {
		if len(m) > 1 && ValidateLinuxUsername(m[1]) == nil {
			candidates[m[1]] = struct{}{}
		}
	}
	if len(candidates) != 1 {
		return ""
	}
	for u := range candidates {
		return u
	}
	return ""
}

// validateAccountLogPath validates that missingPath sits strictly inside
// <homeBaseDir>/<user>/logs/<...> (matching allowedUsers if provided) without traversal or symlink escape.
func validateAccountLogPath(missingPath, homeBaseDir string, fs actionFS, allowedUsers []string) (string, string, bool) {
	if missingPath == "" || strings.ContainsRune(missingPath, '\x00') {
		return "", "", false
	}
	if !filepath.IsAbs(missingPath) {
		return "", "", false
	}
	for _, seg := range strings.Split(filepath.ToSlash(missingPath), "/") {
		if seg == ".." {
			return "", "", false
		}
	}

	if homeBaseDir == "" {
		homeBaseDir = "/home"
	}
	if fs == nil {
		fs = osActionFS{}
	}

	cleanBase := filepath.Clean(homeBaseDir)
	cleanTarget := filepath.Clean(missingPath)

	rel, err := filepath.Rel(cleanBase, cleanTarget)
	if err != nil {
		return "", "", false
	}
	slashRel := filepath.ToSlash(rel)
	if slashRel == "." || slashRel == ".." || strings.HasPrefix(slashRel, "../") {
		return "", "", false
	}

	parts := strings.Split(slashRel, "/")
	// Expected minimum segments: <user> / logs / <file>
	if len(parts) < 3 || parts[1] != "logs" {
		return "", "", false
	}
	candidateUser := parts[0]
	if err := ValidateLinuxUsername(candidateUser); err != nil {
		return "", "", false
	}

	if len(allowedUsers) > 0 {
		matched := false
		for _, u := range allowedUsers {
			if u == candidateUser {
				matched = true
				break
			}
		}
		if !matched {
			return "", "", false
		}
	}

	lastSeg := parts[len(parts)-1]
	if lastSeg == "" || lastSeg == "." || lastSeg == ".." {
		return "", "", false
	}

	// Verify neither /home/<user> nor /home/<user>/logs is a symlink escaping expected location.
	userHome := filepath.Join(cleanBase, candidateUser)
	logsRoot := filepath.Join(userHome, "logs")
	for _, checkDir := range []string{userHome, logsRoot} {
		if lInfo, lErr := fs.Lstat(checkDir); lErr == nil && lInfo.Mode()&os.ModeSymlink != 0 {
			return "", "", false
		}
	}

	// Walk any existing sub-directories inside logsRoot to ensure no intermediate symlink escapes logsRoot.
	if resolvedRoot, evalErr := filepath.EvalSymlinks(logsRoot); evalErr == nil {
		parent := filepath.Dir(cleanTarget)
		for parent != logsRoot && strings.HasPrefix(parent, logsRoot+string(filepath.Separator)) {
			if lInfo, lErr := fs.Lstat(parent); lErr == nil && lInfo.Mode()&os.ModeSymlink != 0 {
				return "", "", false
			}
			if evalParent, pErr := filepath.EvalSymlinks(parent); pErr == nil {
				r, rErr := filepath.Rel(resolvedRoot, evalParent)
				if rErr != nil || r == ".." || strings.HasPrefix(r, "../") {
					return "", "", false
				}
			}
			next := filepath.Dir(parent)
			if next == parent {
				break
			}
			parent = next
		}
	}

	return candidateUser, cleanTarget, true
}

// runNginxTestWithLogRecovery executes `nginx -t` and, if it fails due to missing log file(s)
// strictly inside /home/<user>/logs, creates the missing log directory/file and retries `nginx -t` once.
func runNginxTestWithLogRecovery(
	ctx context.Context,
	executor commandExecutor,
	fs actionFS,
	homeBaseDir string,
	allowedUsers []string,
) ([]byte, error) {
	if executor == nil {
		executor = osCommandExecutor{}
	}
	if fs == nil {
		fs = osActionFS{}
	}
	if homeBaseDir == "" {
		homeBaseDir = "/home"
	}

	if _, err := executor.LookPath("nginx"); err != nil {
		return nil, nil
	}

	out, err := executor.CombinedOutput(ctx, "nginx", "-t")
	if err == nil {
		return out, nil
	}

	matches := nginxMissingFileRegex.FindAllStringSubmatch(string(out), -1)
	if len(matches) == 0 {
		return out, err
	}

	recoveredAny := false
	for _, m := range matches {
		if len(m) < 2 {
			continue
		}
		targetUser, cleanLogPath, ok := validateAccountLogPath(m[1], homeBaseDir, fs, allowedUsers)
		if !ok {
			continue
		}

		// Ensure base account logs dir and standard files first
		if prepErr := ensureAccountLogsInBase(ctx, nil, fs, homeBaseDir, targetUser); prepErr != nil {
			continue
		}

		// Also ensure any nested subdirectories and the exact missing log file exist
		logParent := filepath.Dir(cleanLogPath)
		logsRoot := filepath.Join(filepath.Clean(homeBaseDir), targetUser, "logs")
		if logParent != logsRoot {
			if mkErr := fs.MkdirAll(logParent, 0750); mkErr != nil {
				continue
			}
			// Fix permissions/ownership for every directory from logParent up to logsRoot
			cur := logParent
			for cur != logsRoot && strings.HasPrefix(cur, logsRoot+string(filepath.Separator)) {
				_ = fs.Chmod(cur, 0750)
				_ = applyOwnership(ctx, nil, fs, targetUser, cur)
				parent := filepath.Dir(cur)
				if parent == cur {
					break
				}
				cur = parent
			}
		}

		if fileErr := ensureSingleLogFile(ctx, nil, fs, targetUser, cleanLogPath); fileErr != nil {
			continue
		}

		recoveredAny = true
	}

	if !recoveredAny {
		return out, err
	}

	// Retry nginx -t exactly once
	return executor.CombinedOutput(ctx, "nginx", "-t")
}
