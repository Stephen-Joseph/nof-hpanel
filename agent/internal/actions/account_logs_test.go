package actions

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

type faultyActionFS struct {
	*trackedDiskFS
	mkdirAllFn func(next func(string, os.FileMode) error, path string, perm os.FileMode) error
	chmodFn    func(next func(string, os.FileMode) error, path string, mode os.FileMode) error
	chownFn    func(next func(string, int, int) error, path string, uid, gid int) error
}

func (f *faultyActionFS) MkdirAll(path string, perm os.FileMode) error {
	if f.mkdirAllFn != nil {
		return f.mkdirAllFn(f.trackedDiskFS.MkdirAll, path, perm)
	}
	return f.trackedDiskFS.MkdirAll(path, perm)
}

func (f *faultyActionFS) Chmod(path string, mode os.FileMode) error {
	if f.chmodFn != nil {
		return f.chmodFn(f.trackedDiskFS.Chmod, path, mode)
	}
	return f.trackedDiskFS.Chmod(path, mode)
}

func (f *faultyActionFS) Chown(path string, uid, gid int) error {
	if f.chownFn != nil {
		return f.chownFn(f.trackedDiskFS.Chown, path, uid, gid)
	}
	return f.trackedDiskFS.Chown(path, uid, gid)
}

type recordingAccountExecutor struct {
	*fakeCommandExecutor
	combinedCommands []string
}

func (r *recordingAccountExecutor) CombinedOutput(ctx context.Context, name string, args ...string) ([]byte, error) {
	r.combinedCommands = append(r.combinedCommands, r.key(name, args...))
	return r.fakeCommandExecutor.CombinedOutput(ctx, name, args...)
}

type nginxSequenceExecutor struct {
	nginxTestResults []fakeCommandResult
	nginxTestCalls   int
	reloadCalls      int
	reloadErr        error
	commands         []string
	lookups          map[string]bool
}

func (e *nginxSequenceExecutor) CombinedOutput(_ context.Context, name string, args ...string) ([]byte, error) {
	cmd := name
	if len(args) > 0 {
		cmd += " " + strings.Join(args, " ")
	}
	e.commands = append(e.commands, cmd)

	if name == "nginx" && len(args) == 1 && args[0] == "-t" {
		idx := e.nginxTestCalls
		e.nginxTestCalls++
		if idx < len(e.nginxTestResults) {
			return e.nginxTestResults[idx].out, e.nginxTestResults[idx].err
		}
		if len(e.nginxTestResults) > 0 {
			last := e.nginxTestResults[len(e.nginxTestResults)-1]
			return last.out, last.err
		}
		return []byte("nginx: configuration file /etc/nginx/nginx.conf test is successful"), nil
	}
	return []byte{}, nil
}

func (e *nginxSequenceExecutor) Run(_ context.Context, name string, args ...string) error {
	cmd := name
	if len(args) > 0 {
		cmd += " " + strings.Join(args, " ")
	}
	e.commands = append(e.commands, cmd)
	if name == "systemctl" && len(args) >= 2 && args[0] == "reload" && args[1] == "nginx" {
		e.reloadCalls++
		return e.reloadErr
	}
	return nil
}

func (e *nginxSequenceExecutor) LookPath(file string) (string, error) {
	if e.lookups != nil && !e.lookups[file] {
		return "", errors.New("not found")
	}
	return "/usr/sbin/" + file, nil
}

func assertPathPermAndOwner(t *testing.T, fs actionFS, path string, wantDir bool, wantPerm os.FileMode, wantUID, wantGID int) {
	t.Helper()
	info, err := fs.Stat(path)
	if err != nil {
		t.Fatalf("stat %s failed: %v", path, err)
	}
	if wantDir && !info.IsDir() {
		t.Fatalf("expected %s to be a directory", path)
	}
	if !wantDir && info.IsDir() {
		t.Fatalf("expected %s to be a regular file, got directory", path)
	}
	if perm := info.Mode().Perm(); perm != wantPerm {
		t.Errorf("mode on %s = %04o, want %04o", path, perm, wantPerm)
	}
	uid, gid, ok := fs.FileOwner(info)
	if !ok {
		t.Fatalf("expected owner metadata on %s", path)
	}
	if uid != wantUID || gid != wantGID {
		t.Errorf("owner on %s = %d:%d, want %d:%d", path, uid, gid, wantUID, wantGID)
	}
}

func assertAccountLogsReady(t *testing.T, fs actionFS, homeBase, username string) {
	t.Helper()
	uid, gid, ok, err := fs.LookupUser(username)
	if err != nil || !ok {
		t.Fatalf("lookup user %s failed (ok=%v): %v", username, ok, err)
	}

	logsDir := filepath.Join(homeBase, username, "logs")
	assertPathPermAndOwner(t, fs, logsDir, true, 0750, uid, gid)
	assertPathPermAndOwner(t, fs, filepath.Join(logsDir, "access.log"), false, 0640, uid, gid)
	assertPathPermAndOwner(t, fs, filepath.Join(logsDir, "error.log"), false, 0640, uid, gid)
}

func newAccountCreateTestExecutor() *fakeCommandExecutor {
	return &fakeCommandExecutor{
		runErrors: map[string]error{
			"id -u cust01": errors.New("user not found"),
		},
		combinedResult: map[string]fakeCommandResult{},
		lookups: map[string]bool{
			"setquota":   true,
			"php-fpm8.4": true,
			"nginx":      true,
			"systemctl":  true,
		},
	}
}

func TestAccountCreateLogsDirAndFilesIdempotentAndRepairsOwnership(t *testing.T) {
	exec := newAccountCreateTestExecutor()
	trackedFS := newTestTrackedFS()
	action := newTestAction(t, exec).WithFS(trackedFS)

	logsDir := filepath.Join(action.homeBaseDir, "cust01", "logs")
	if err := os.MkdirAll(logsDir, 0777); err != nil {
		t.Fatalf("pre-create logs dir: %v", err)
	}
	if err := os.Chmod(logsDir, 0777); err != nil {
		t.Fatalf("chmod logs dir: %v", err)
	}
	trackedFS.SetOwner(logsDir, 0, 0)

	accessLog := filepath.Join(logsDir, "access.log")
	if err := os.WriteFile(accessLog, []byte("existing line\n"), 0666); err != nil {
		t.Fatalf("pre-create access.log: %v", err)
	}
	if err := os.Chmod(accessLog, 0666); err != nil {
		t.Fatalf("chmod access.log: %v", err)
	}
	trackedFS.SetOwner(accessLog, 0, 0)

	res, err := action.Execute(context.Background(), testPayload(), false)
	if err != nil {
		t.Fatalf("expected account.create success, got error: %v", err)
	}
	if !res.Success {
		t.Fatalf("expected res.Success=true, got error: %s", res.Error)
	}

	assertAccountLogsReady(t, trackedFS, action.homeBaseDir, "cust01")

	content, err := os.ReadFile(accessLog)
	if err != nil {
		t.Fatalf("read access.log: %v", err)
	}
	if string(content) != "existing line\n" {
		t.Errorf("expected access.log content %q, got %q", "existing line\n", string(content))
	}

	// Idempotent re-run must preserve existing log content and pass verification.
	delete(exec.runErrors, "id -u cust01")
	res2, err2 := action.Execute(context.Background(), testPayload(), false)
	if err2 != nil {
		t.Fatalf("expected idempotent rerun success, got error: %v", err2)
	}
	if !res2.Success {
		t.Fatalf("expected idempotent rerun Success=true, got error: %s", res2.Error)
	}

	assertAccountLogsReady(t, trackedFS, action.homeBaseDir, "cust01")

	content2, err := os.ReadFile(accessLog)
	if err != nil {
		t.Fatalf("read access.log after rerun: %v", err)
	}
	if string(content2) != "existing line\n" {
		t.Errorf("expected access.log content preserved on rerun %q, got %q", "existing line\n", string(content2))
	}
}

func TestAccountCreateFakeFSRefusesLogsFailsAtDirectoriesStepNotVhost(t *testing.T) {
	baseExec := newAccountCreateTestExecutor()
	recExec := &recordingAccountExecutor{fakeCommandExecutor: baseExec}
	fakeFS := &faultyActionFS{
		trackedDiskFS: newTestTrackedFS(),
		mkdirAllFn: func(next func(string, os.FileMode) error, path string, perm os.FileMode) error {
			if filepath.Base(filepath.Clean(path)) == "logs" {
				return errors.New("simulated permission denied creating logs")
			}
			return next(path, perm)
		},
	}

	action := newTestAction(t, baseExec).WithFS(fakeFS)
	action.executor = recExec

	res, err := action.Execute(context.Background(), testPayload(), false)
	if err == nil {
		t.Fatal("expected error when logs directory creation is refused, got nil")
	}
	if res == nil || res.Success {
		t.Fatalf("expected res.Success=false, got %+v", res)
	}
	if !strings.Contains(res.Error, "step 'directories' failed") {
		t.Errorf("expected error to mention %q, got %q", "step 'directories' failed", res.Error)
	}
	if !strings.Contains(res.Error, "logs") {
		t.Errorf("expected error to mention %q, got %q", "logs", res.Error)
	}
	if strings.Contains(res.Error, "step 'vhost' failed") {
		t.Errorf("expected failure before vhost step, got %q", res.Error)
	}

	poolFile := filepath.Join(action.phpConfigBaseDir, "8.4", "fpm", "pool.d", "cust01.conf")
	if _, statErr := os.Stat(poolFile); !os.IsNotExist(statErr) {
		t.Errorf("expected PHP-FPM pool file %s not to exist (stat err: %v)", poolFile, statErr)
	}

	vhostFile := filepath.Join(action.vhostAvailableDir, "cust01.example.com.conf")
	if _, statErr := os.Stat(vhostFile); !os.IsNotExist(statErr) {
		t.Errorf("expected Nginx vhost file %s not to exist (stat err: %v)", vhostFile, statErr)
	}

	for _, cmd := range recExec.combinedCommands {
		if cmd == "nginx -t" {
			t.Errorf("expected nginx -t NOT to be called, recorded combined commands: %v", recExec.combinedCommands)
		}
	}
	for _, cmd := range recExec.commands {
		if cmd == "nginx -t" {
			t.Errorf("expected nginx -t NOT to be called, recorded run commands: %v", recExec.commands)
		}
	}
}

func TestAccountCreateDirectoriesStepVerificationCatchesMissingOwnerOrMode(t *testing.T) {
	subdirs := []string{"public_html", "logs", "tmp", "backups", ".ssh"}

	for _, dirName := range subdirs {
		dirName := dirName
		t.Run("absent_"+dirName, func(t *testing.T) {
			exec := newAccountCreateTestExecutor()
			trackedFS := newTestTrackedFS()
			action := newTestAction(t, exec).WithFS(trackedFS)
			targetPath := filepath.Join(action.homeBaseDir, "cust01", dirName)

			fakeFS := &faultyActionFS{
				trackedDiskFS: trackedFS,
				mkdirAllFn: func(next func(string, os.FileMode) error, path string, perm os.FileMode) error {
					if filepath.Clean(path) == filepath.Clean(targetPath) {
						return nil
					}
					return next(path, perm)
				},
			}
			action.WithFS(fakeFS)

			res, err := action.Execute(context.Background(), testPayload(), false)
			if err == nil {
				t.Fatalf("expected error for absent %s, got nil", targetPath)
			}
			if res == nil || res.Success {
				t.Fatalf("expected res.Success=false for absent %s", targetPath)
			}
			if !strings.Contains(res.Error, "step 'directories' failed") {
				t.Errorf("expected step 'directories' failed, got %q", res.Error)
			}
			if !strings.Contains(res.Error, targetPath) {
				t.Errorf("expected error to mention offending path %q, got %q", targetPath, res.Error)
			}
		})
	}

	ownerTargets := []struct {
		name    string
		relPath string
	}{
		{"public_html", "public_html"},
		{"logs", "logs"},
		{"tmp", "tmp"},
		{"backups", "backups"},
		{"ssh", ".ssh"},
		{"access_log", filepath.Join("logs", "access.log")},
		{"error_log", filepath.Join("logs", "error.log")},
	}

	for _, tc := range ownerTargets {
		tc := tc
		t.Run("wrong_owner_"+tc.name, func(t *testing.T) {
			exec := newAccountCreateTestExecutor()
			trackedFS := newTestTrackedFS()
			action := newTestAction(t, exec).WithFS(trackedFS)
			targetPath := filepath.Join(action.homeBaseDir, "cust01", tc.relPath)

			fakeFS := &faultyActionFS{
				trackedDiskFS: trackedFS,
				chownFn: func(next func(string, int, int) error, path string, uid, gid int) error {
					if filepath.Clean(path) == filepath.Clean(targetPath) {
						return nil
					}
					return next(path, uid, gid)
				},
			}
			action.WithFS(fakeFS)

			res, err := action.Execute(context.Background(), testPayload(), false)
			if err == nil {
				t.Fatalf("expected error for wrong owner on %s, got nil", targetPath)
			}
			if res == nil || res.Success {
				t.Fatalf("expected res.Success=false for wrong owner on %s", targetPath)
			}
			if !strings.Contains(res.Error, "step 'directories' failed") {
				t.Errorf("expected step 'directories' failed, got %q", res.Error)
			}
			if !strings.Contains(res.Error, targetPath) {
				t.Errorf("expected error to mention offending path %q, got %q", targetPath, res.Error)
			}
		})
	}

	modeTargets := []struct {
		name      string
		relPath   string
		isDir     bool
		wrongMode os.FileMode
	}{
		{"public_html", "public_html", true, 0777},
		{"logs", "logs", true, 0777},
		{"tmp", "tmp", true, 0755},
		{"backups", "backups", true, 0755},
		{"ssh", ".ssh", true, 0755},
		{"access_log", filepath.Join("logs", "access.log"), false, 0666},
	}

	for _, tc := range modeTargets {
		tc := tc
		t.Run("wrong_mode_"+tc.name, func(t *testing.T) {
			exec := newAccountCreateTestExecutor()
			trackedFS := newTestTrackedFS()
			action := newTestAction(t, exec).WithFS(trackedFS)
			targetPath := filepath.Join(action.homeBaseDir, "cust01", tc.relPath)

			if tc.isDir {
				if err := os.MkdirAll(targetPath, tc.wrongMode); err != nil {
					t.Fatalf("pre-create dir %s: %v", targetPath, err)
				}
			} else {
				if err := os.MkdirAll(filepath.Dir(targetPath), 0750); err != nil {
					t.Fatalf("pre-create parent for %s: %v", targetPath, err)
				}
				if err := os.WriteFile(targetPath, []byte{}, tc.wrongMode); err != nil {
					t.Fatalf("pre-create file %s: %v", targetPath, err)
				}
			}
			if err := os.Chmod(targetPath, tc.wrongMode); err != nil {
				t.Fatalf("chmod %s: %v", targetPath, err)
			}

			fakeFS := &faultyActionFS{
				trackedDiskFS: trackedFS,
				chmodFn: func(next func(string, os.FileMode) error, path string, mode os.FileMode) error {
					if filepath.Clean(path) == filepath.Clean(targetPath) {
						return nil
					}
					return next(path, mode)
				},
			}
			action.WithFS(fakeFS)

			res, err := action.Execute(context.Background(), testPayload(), false)
			if err == nil {
				t.Fatalf("expected error for wrong mode on %s, got nil", targetPath)
			}
			if res == nil || res.Success {
				t.Fatalf("expected res.Success=false for wrong mode on %s", targetPath)
			}
			if !strings.Contains(res.Error, "step 'directories' failed") {
				t.Errorf("expected step 'directories' failed, got %q", res.Error)
			}
			if !strings.Contains(res.Error, targetPath) {
				t.Errorf("expected error to mention offending path %q, got %q", targetPath, res.Error)
			}
		})
	}
}

func TestVhostWritersCreateLogsWhenAbsentAndFailClearlyOnError(t *testing.T) {
	refuseLogsFn := func(next func(string, os.FileMode) error, path string, perm os.FileMode) error {
		if filepath.Base(filepath.Clean(path)) == "logs" {
			return errors.New("simulated permission denied creating logs")
		}
		return next(path, perm)
	}

	t.Run("vhost.write", func(t *testing.T) {
		root := t.TempDir()
		availDir := filepath.Join(root, "sites-available")
		enabledDir := filepath.Join(root, "sites-enabled")
		homeBase := filepath.Join(root, "home")

		exec := &nginxSequenceExecutor{}
		trackedFS := newTestTrackedFS()
		act := NewVhostWriteActionForTest(exec, availDir, enabledDir).
			WithHomeBaseDir(homeBase).
			WithFS(trackedFS)

		payload, _ := json.Marshal(VhostWritePayload{
			Username:     "alice",
			Domain:       "alice.example.com",
			DocumentRoot: "/home/alice/public_html",
		})
		res, err := act.Execute(context.Background(), payload, false)
		if err != nil || !res.Success {
			t.Fatalf("expected vhost.write success, got err=%v res=%+v", err, res)
		}
		assertAccountLogsReady(t, trackedFS, homeBase, "alice")

		// Failure mode on separate temp dir must refuse before writing vhost files.
		errRoot := t.TempDir()
		errAvail := filepath.Join(errRoot, "sites-available")
		errEnabled := filepath.Join(errRoot, "sites-enabled")
		errHome := filepath.Join(errRoot, "home")
		errExec := &nginxSequenceExecutor{}
		fakeFS := &faultyActionFS{trackedDiskFS: newTestTrackedFS(), mkdirAllFn: refuseLogsFn}

		errAct := NewVhostWriteActionForTest(errExec, errAvail, errEnabled).
			WithHomeBaseDir(errHome).
			WithFS(fakeFS)

		errRes, err := errAct.Execute(context.Background(), payload, false)
		expectedLogsPath := filepath.Join(errHome, "alice", "logs")
		if err == nil || errRes == nil || errRes.Success {
			t.Fatalf("expected vhost.write failure when logs creation fails")
		}
		if !strings.Contains(errRes.Error, expectedLogsPath) {
			t.Errorf("expected error to name logs path %q, got %q", expectedLogsPath, errRes.Error)
		}
		if _, statErr := os.Stat(filepath.Join(errAvail, "alice.example.com.conf")); !os.IsNotExist(statErr) {
			t.Errorf("expected broken vhost not to be written on logs failure (stat err: %v)", statErr)
		}
		if errExec.nginxTestCalls != 0 {
			t.Errorf("expected nginx -t not to be called when logs creation fails, got %d calls", errExec.nginxTestCalls)
		}
	})

	t.Run("vhost.regenerate_all", func(t *testing.T) {
		root := t.TempDir()
		availDir := filepath.Join(root, "sites-available")
		enabledDir := filepath.Join(root, "sites-enabled")
		homeBase := filepath.Join(root, "home")

		exec := &nginxSequenceExecutor{}
		trackedFS := newTestTrackedFS()
		act := NewVhostRegenerateAllActionForTest(availDir, enabledDir).
			WithExecutor(exec).
			WithHomeBaseDir(homeBase).
			WithFS(trackedFS).
			WithIsLinux(true)

		payload, _ := json.Marshal(VhostRegenerateAllPayload{
			Vhosts: []VhostRegenerateItem{
				{
					Username:     "alice",
					Domain:       "alice.example.com",
					DocumentRoot: "/home/alice/public_html",
					AppProfile:   "php-generic",
				},
			},
		})
		res, err := act.Execute(context.Background(), payload, false)
		if err != nil || !res.Success {
			t.Fatalf("expected vhost.regenerate_all success, got err=%v res=%+v", err, res)
		}
		assertAccountLogsReady(t, trackedFS, homeBase, "alice")

		// Failure mode
		errRoot := t.TempDir()
		errAvail := filepath.Join(errRoot, "sites-available")
		errEnabled := filepath.Join(errRoot, "sites-enabled")
		errHome := filepath.Join(errRoot, "home")
		errExec := &nginxSequenceExecutor{}
		fakeFS := &faultyActionFS{trackedDiskFS: newTestTrackedFS(), mkdirAllFn: refuseLogsFn}

		errAct := NewVhostRegenerateAllActionForTest(errAvail, errEnabled).
			WithExecutor(errExec).
			WithHomeBaseDir(errHome).
			WithFS(fakeFS).
			WithIsLinux(true)

		errRes, err := errAct.Execute(context.Background(), payload, false)
		expectedLogsPath := filepath.Join(errHome, "alice", "logs")
		if err == nil || errRes == nil || errRes.Success {
			t.Fatalf("expected vhost.regenerate_all failure when logs creation fails")
		}
		if !strings.Contains(errRes.Error, expectedLogsPath) {
			t.Errorf("expected error to name logs path %q, got %q", expectedLogsPath, errRes.Error)
		}
		if _, statErr := os.Stat(filepath.Join(errAvail, "alice.example.com.conf")); !os.IsNotExist(statErr) {
			t.Errorf("expected broken vhost not to be written on logs failure (stat err: %v)", statErr)
		}
		if errExec.nginxTestCalls != 0 {
			t.Errorf("expected nginx -t not to be called when logs creation fails, got %d calls", errExec.nginxTestCalls)
		}
	})

	t.Run("nginx.domain.write", func(t *testing.T) {
		initialCfg, err := RenderVhostConfig(VhostTemplateData{
			Username:     "alice",
			Domain:       "alice.example.com",
			DocumentRoot: "/home/alice/public_html",
		})
		if err != nil {
			t.Fatalf("render initial vhost: %v", err)
		}

		root := t.TempDir()
		availDir := filepath.Join(root, "sites-available")
		backupDir := filepath.Join(root, "backups")
		homeBase := filepath.Join(root, "home")
		if err := os.MkdirAll(availDir, 0755); err != nil {
			t.Fatalf("mkdir availDir: %v", err)
		}
		availPath := filepath.Join(availDir, "alice.example.com.conf")
		if err := os.WriteFile(availPath, []byte(initialCfg), 0640); err != nil {
			t.Fatalf("write initial vhost: %v", err)
		}

		exec := &nginxSequenceExecutor{}
		trackedFS := newTestTrackedFS()
		act := NewNginxDomainWriteActionForTest(exec, availDir, backupDir).
			WithHomeBaseDir(homeBase).
			WithFS(trackedFS)

		payload, _ := json.Marshal(NginxDomainWritePayload{
			Domain:      "alice.example.com",
			Username:    "alice",
			CustomBlock: "    gzip on;",
		})
		res, err := act.Execute(context.Background(), payload, false)
		if err != nil || !res.Success {
			t.Fatalf("expected nginx.domain.write success, got err=%v res=%+v", err, res)
		}
		assertAccountLogsReady(t, trackedFS, homeBase, "alice")

		// Failure mode must keep existing vhost untouched.
		errRoot := t.TempDir()
		errAvail := filepath.Join(errRoot, "sites-available")
		errBackup := filepath.Join(errRoot, "backups")
		errHome := filepath.Join(errRoot, "home")
		if err := os.MkdirAll(errAvail, 0755); err != nil {
			t.Fatalf("mkdir errAvail: %v", err)
		}
		errAvailPath := filepath.Join(errAvail, "alice.example.com.conf")
		if err := os.WriteFile(errAvailPath, []byte(initialCfg), 0640); err != nil {
			t.Fatalf("write initial vhost for failure test: %v", err)
		}

		errExec := &nginxSequenceExecutor{}
		fakeFS := &faultyActionFS{trackedDiskFS: newTestTrackedFS(), mkdirAllFn: refuseLogsFn}
		errAct := NewNginxDomainWriteActionForTest(errExec, errAvail, errBackup).
			WithHomeBaseDir(errHome).
			WithFS(fakeFS)

		errRes, err := errAct.Execute(context.Background(), payload, false)
		expectedLogsPath := filepath.Join(errHome, "alice", "logs")
		if err == nil || errRes == nil || errRes.Success {
			t.Fatalf("expected nginx.domain.write failure when logs creation fails")
		}
		if !strings.Contains(errRes.Error, expectedLogsPath) {
			t.Errorf("expected error to name logs path %q, got %q", expectedLogsPath, errRes.Error)
		}
		afterBytes, readErr := os.ReadFile(errAvailPath)
		if readErr != nil {
			t.Fatalf("read vhost after failure: %v", readErr)
		}
		if string(afterBytes) != initialCfg {
			t.Errorf("expected existing vhost to remain unmodified when logs creation fails")
		}
		if errExec.nginxTestCalls != 0 {
			t.Errorf("expected nginx -t not to be called when logs creation fails, got %d calls", errExec.nginxTestCalls)
		}
	})

	t.Run("ssl.issue_applyHttpsVhost", func(t *testing.T) {
		initialCfg, err := RenderVhostConfig(VhostTemplateData{
			Username:     "alice",
			Domain:       "alice.example.com",
			DocumentRoot: "/home/alice/public_html",
		})
		if err != nil {
			t.Fatalf("render initial vhost: %v", err)
		}

		root := t.TempDir()
		availDir := filepath.Join(root, "sites-available")
		enabledDir := filepath.Join(root, "sites-enabled")
		acmeDir := filepath.Join(root, "_acme")
		homeBase := filepath.Join(root, "home")
		if err := os.MkdirAll(availDir, 0755); err != nil {
			t.Fatalf("mkdir availDir: %v", err)
		}
		availPath := filepath.Join(availDir, "alice.example.com.conf")
		if err := os.WriteFile(availPath, []byte(initialCfg), 0640); err != nil {
			t.Fatalf("write initial vhost: %v", err)
		}

		exec := &nginxSequenceExecutor{}
		trackedFS := newTestTrackedFS()
		act := NewSslIssueActionForTest(nil, nil, availDir, enabledDir, acmeDir).
			WithExecutor(exec).
			WithHomeBaseDir(homeBase).
			WithFS(trackedFS)

		sslPayload := SslIssuePayload{
			Domain:       "alice.example.com",
			Email:        "ssl@alice.example.com",
			Username:     "alice",
			DocumentRoot: "/home/alice/public_html",
		}
		certPath := "/etc/letsencrypt/live/alice.example.com/fullchain.pem"
		keyPath := "/etc/letsencrypt/live/alice.example.com/privkey.pem"

		_, err = act.applyHttpsVhost(context.Background(), sslPayload, availPath, certPath, keyPath, nil)
		if err != nil {
			t.Fatalf("expected applyHttpsVhost success, got err=%v", err)
		}
		assertAccountLogsReady(t, trackedFS, homeBase, "alice")

		updatedBytes, readErr := os.ReadFile(availPath)
		if readErr != nil {
			t.Fatalf("read updated HTTPS vhost: %v", readErr)
		}
		if !strings.Contains(string(updatedBytes), certPath) {
			t.Errorf("expected HTTPS vhost to include cert path %s", certPath)
		}

		// Failure mode must leave HTTP vhost unmodified.
		errRoot := t.TempDir()
		errAvail := filepath.Join(errRoot, "sites-available")
		errEnabled := filepath.Join(errRoot, "sites-enabled")
		errAcme := filepath.Join(errRoot, "_acme")
		errHome := filepath.Join(errRoot, "home")
		if err := os.MkdirAll(errAvail, 0755); err != nil {
			t.Fatalf("mkdir errAvail: %v", err)
		}
		errAvailPath := filepath.Join(errAvail, "alice.example.com.conf")
		if err := os.WriteFile(errAvailPath, []byte(initialCfg), 0640); err != nil {
			t.Fatalf("write initial vhost for failure test: %v", err)
		}

		errExec := &nginxSequenceExecutor{}
		fakeFS := &faultyActionFS{trackedDiskFS: newTestTrackedFS(), mkdirAllFn: refuseLogsFn}
		errAct := NewSslIssueActionForTest(nil, nil, errAvail, errEnabled, errAcme).
			WithExecutor(errExec).
			WithHomeBaseDir(errHome).
			WithFS(fakeFS)

		_, err = errAct.applyHttpsVhost(context.Background(), sslPayload, errAvailPath, certPath, keyPath, nil)
		expectedLogsPath := filepath.Join(errHome, "alice", "logs")
		if err == nil {
			t.Fatalf("expected applyHttpsVhost failure when logs creation fails")
		}
		if !strings.Contains(err.Error(), expectedLogsPath) {
			t.Errorf("expected error to name logs path %q, got %q", expectedLogsPath, err.Error())
		}
		afterBytes, readErr := os.ReadFile(errAvailPath)
		if readErr != nil {
			t.Fatalf("read vhost after failure: %v", readErr)
		}
		if string(afterBytes) != initialCfg {
			t.Errorf("expected existing vhost to remain unmodified when logs creation fails")
		}
		if errExec.nginxTestCalls != 0 {
			t.Errorf("expected nginx -t not to be called when logs creation fails, got %d calls", errExec.nginxTestCalls)
		}
	})
}

func TestVhostWriteRepairsRootOwnedLogsDirectoryAndFiles(t *testing.T) {
	root := t.TempDir()
	availDir := filepath.Join(root, "sites-available")
	enabledDir := filepath.Join(root, "sites-enabled")
	homeBase := filepath.Join(root, "home")

	trackedFS := newTestTrackedFS()
	logsDir := filepath.Join(homeBase, "alice", "logs")
	if err := os.MkdirAll(logsDir, 0777); err != nil {
		t.Fatalf("pre-create logs dir: %v", err)
	}
	if err := os.Chmod(logsDir, 0777); err != nil {
		t.Fatalf("chmod logs dir: %v", err)
	}
	trackedFS.SetOwner(logsDir, 0, 0)

	accessLog := filepath.Join(logsDir, "access.log")
	if err := os.WriteFile(accessLog, []byte("GET / 200\n"), 0666); err != nil {
		t.Fatalf("pre-create access.log: %v", err)
	}
	if err := os.Chmod(accessLog, 0666); err != nil {
		t.Fatalf("chmod access.log: %v", err)
	}
	trackedFS.SetOwner(accessLog, 0, 0)

	exec := &nginxSequenceExecutor{}
	act := NewVhostWriteActionForTest(exec, availDir, enabledDir).
		WithHomeBaseDir(homeBase).
		WithFS(trackedFS)

	payload, _ := json.Marshal(VhostWritePayload{
		Username:     "alice",
		Domain:       "alice.example.com",
		DocumentRoot: "/home/alice/public_html",
	})

	res, err := act.Execute(context.Background(), payload, false)
	if err != nil || !res.Success {
		t.Fatalf("expected vhost.write success, got err=%v res=%+v", err, res)
	}

	assertAccountLogsReady(t, trackedFS, homeBase, "alice")

	content, err := os.ReadFile(accessLog)
	if err != nil {
		t.Fatalf("read access.log: %v", err)
	}
	if string(content) != "GET / 200\n" {
		t.Errorf("expected access.log content %q preserved, got %q", "GET / 200\n", string(content))
	}
}

func TestNginxTestLogRecoveryCreatesMissingLogInsideAccountLogsAndRetriesOnce(t *testing.T) {
	t.Run("recovers missing domain log and succeeds on retry", func(t *testing.T) {
		root := t.TempDir()
		availDir := filepath.Join(root, "sites-available")
		enabledDir := filepath.Join(root, "sites-enabled")
		homeBase := filepath.Join(root, "home")

		missingLog := filepath.Join(homeBase, "alice", "logs", "example.com_access.log")
		exec := &nginxSequenceExecutor{
			nginxTestResults: []fakeCommandResult{
				{
					out: []byte(fmt.Sprintf("nginx: [emerg] open() \"%s\" failed (2: No such file or directory)", missingLog)),
					err: errors.New("exit status 1"),
				},
				{
					out: []byte("nginx: configuration file /etc/nginx/nginx.conf test is successful"),
					err: nil,
				},
			},
		}

		trackedFS := newTestTrackedFS()
		act := NewVhostWriteActionForTest(exec, availDir, enabledDir).
			WithHomeBaseDir(homeBase).
			WithFS(trackedFS)

		payload, _ := json.Marshal(VhostWritePayload{
			Username:     "alice",
			Domain:       "example.com",
			DocumentRoot: "/home/alice/public_html",
		})
		res, err := act.Execute(context.Background(), payload, false)
		if err != nil || !res.Success {
			t.Fatalf("expected vhost.write to succeed after log recovery, got err=%v res=%+v", err, res)
		}

		if exec.nginxTestCalls != 2 {
			t.Errorf("expected nginx -t to be called 2 times (initial + 1 retry), got %d", exec.nginxTestCalls)
		}
		if exec.reloadCalls != 1 {
			t.Errorf("expected nginx reload to be called once, got %d", exec.reloadCalls)
		}

		uid, gid, ok, lookupErr := trackedFS.LookupUser("alice")
		if lookupErr != nil || !ok {
			t.Fatalf("lookup user alice failed: %v", lookupErr)
		}
		assertPathPermAndOwner(t, trackedFS, missingLog, false, 0640, uid, gid)
	})

	t.Run("retries at most once and rolls back when nginx -t continues failing", func(t *testing.T) {
		root := t.TempDir()
		availDir := filepath.Join(root, "sites-available")
		enabledDir := filepath.Join(root, "sites-enabled")
		homeBase := filepath.Join(root, "home")

		missingLog := filepath.Join(homeBase, "alice", "logs", "example.com_access.log")
		failMsg := []byte(fmt.Sprintf("nginx: [emerg] open() \"%s\" failed (2: No such file or directory)", missingLog))
		exec := &nginxSequenceExecutor{
			nginxTestResults: []fakeCommandResult{
				{out: failMsg, err: errors.New("exit status 1")},
				{out: failMsg, err: errors.New("exit status 1")},
			},
		}

		trackedFS := newTestTrackedFS()
		act := NewVhostWriteActionForTest(exec, availDir, enabledDir).
			WithHomeBaseDir(homeBase).
			WithFS(trackedFS)

		payload, _ := json.Marshal(VhostWritePayload{
			Username:     "alice",
			Domain:       "example.com",
			DocumentRoot: "/home/alice/public_html",
		})
		res, err := act.Execute(context.Background(), payload, false)
		if err == nil || res == nil || res.Success {
			t.Fatalf("expected vhost.write to fail when retry fails, got err=%v res=%+v", err, res)
		}

		if exec.nginxTestCalls != 2 {
			t.Errorf("expected nginx -t to be called at most 2 times (retried once), got %d", exec.nginxTestCalls)
		}
		if exec.reloadCalls != 0 {
			t.Errorf("expected nginx reload not to be called on failure, got %d", exec.reloadCalls)
		}
		if _, statErr := os.Stat(filepath.Join(availDir, "example.com.conf")); !os.IsNotExist(statErr) {
			t.Errorf("expected available vhost file to be rolled back/removed, stat err=%v", statErr)
		}
		if _, lstatErr := os.Lstat(filepath.Join(enabledDir, "example.com.conf")); !os.IsNotExist(lstatErr) {
			t.Errorf("expected enabled symlink to be rolled back/removed, lstat err=%v", lstatErr)
		}
	})
}

func TestNginxTestNeverCreatesLogPathOutsideAccountLogs(t *testing.T) {
	cases := []struct {
		name  string
		setup func(t *testing.T, root, homeBase string) (missingPath, checkOutsidePath string)
	}{
		{
			name: "system nginx log path",
			setup: func(t *testing.T, root, homeBase string) (string, string) {
				p := "/var/log/nginx/evil.log"
				return p, p
			},
		},
		{
			name: "public_html inside same account",
			setup: func(t *testing.T, root, homeBase string) (string, string) {
				p := filepath.Join(homeBase, "alice", "public_html", "leak.log")
				return p, p
			},
		},
		{
			name: "dotdot path traversal",
			setup: func(t *testing.T, root, homeBase string) (string, string) {
				missing := filepath.Join(homeBase, "alice", "logs", "..", "..", "etc", "evil.log")
				check := filepath.Join(homeBase, "etc", "evil.log")
				return missing, check
			},
		},
		{
			name: "uncleaned dotdot path traversal",
			setup: func(t *testing.T, root, homeBase string) (string, string) {
				missing := filepath.Join(homeBase, "alice", "logs") + string(filepath.Separator) + ".." + string(filepath.Separator) + ".." + string(filepath.Separator) + "etc" + string(filepath.Separator) + "evil.log"
				check := filepath.Join(homeBase, "etc", "evil.log")
				return missing, check
			},
		},
		{
			name: "other account logs directory",
			setup: func(t *testing.T, root, homeBase string) (string, string) {
				p := filepath.Join(homeBase, "bob", "logs", "other.log")
				return p, p
			},
		},
		{
			name: "symlinked logs directory escape",
			setup: func(t *testing.T, root, homeBase string) (string, string) {
				outsideDir := filepath.Join(root, "outside")
				if err := os.MkdirAll(outsideDir, 0755); err != nil {
					t.Fatalf("mkdir outsideDir: %v", err)
				}
				aliceHome := filepath.Join(homeBase, "alice")
				if err := os.MkdirAll(aliceHome, 0755); err != nil {
					t.Fatalf("mkdir aliceHome: %v", err)
				}
				logsLink := filepath.Join(aliceHome, "logs")
				if err := os.Symlink(outsideDir, logsLink); err != nil {
					t.Fatalf("symlink logs -> outsideDir: %v", err)
				}
				return filepath.Join(logsLink, "evil.log"), filepath.Join(outsideDir, "evil.log")
			},
		},
		{
			name: "symlinked subdir inside logs escape",
			setup: func(t *testing.T, root, homeBase string) (string, string) {
				outsideDir := filepath.Join(root, "outside-nested")
				if err := os.MkdirAll(outsideDir, 0755); err != nil {
					t.Fatalf("mkdir outsideDir: %v", err)
				}
				logsDir := filepath.Join(homeBase, "alice", "logs")
				if err := os.MkdirAll(logsDir, 0750); err != nil {
					t.Fatalf("mkdir logsDir: %v", err)
				}
				nestedLink := filepath.Join(logsDir, "sub")
				if err := os.Symlink(outsideDir, nestedLink); err != nil {
					t.Fatalf("symlink logs/sub -> outsideDir: %v", err)
				}
				return filepath.Join(nestedLink, "evil.log"), filepath.Join(outsideDir, "evil.log")
			},
		},
	}

	for _, tc := range cases {
		tc := tc
		t.Run(tc.name, func(t *testing.T) {
			root := t.TempDir()
			availDir := filepath.Join(root, "sites-available")
			enabledDir := filepath.Join(root, "sites-enabled")
			homeBase := filepath.Join(root, "home")

			missingPath, checkOutsidePath := tc.setup(t, root, homeBase)

			exec := &nginxSequenceExecutor{
				nginxTestResults: []fakeCommandResult{
					{
						out: []byte(fmt.Sprintf("nginx: [emerg] open() \"%s\" failed (2: No such file or directory)", missingPath)),
						err: errors.New("exit status 1"),
					},
				},
			}

			trackedFS := newTestTrackedFS()
			if tc.name == "symlinked logs directory escape" {
				// Also verify direct runNginxTestWithLogRecovery refuses the symlinked logs path without retrying.
				_, recErr := runNginxTestWithLogRecovery(context.Background(), exec, trackedFS, homeBase, []string{"alice"})
				if recErr == nil {
					t.Fatalf("expected direct runNginxTestWithLogRecovery to fail for symlinked logs path")
				}
				if exec.nginxTestCalls != 1 {
					t.Fatalf("expected direct recovery check to invoke nginx -t ONCE, got %d", exec.nginxTestCalls)
				}
				if _, lstatErr := os.Lstat(checkOutsidePath); !os.IsNotExist(lstatErr) {
					t.Fatalf("expected outside path %s NOT to be created by recovery", checkOutsidePath)
				}
				return
			}

			act := NewVhostWriteActionForTest(exec, availDir, enabledDir).
				WithHomeBaseDir(homeBase).
				WithFS(trackedFS)

			payload, _ := json.Marshal(VhostWritePayload{
				Username:     "alice",
				Domain:       "alice.example.com",
				DocumentRoot: "/home/alice/public_html",
			})
			res, err := act.Execute(context.Background(), payload, false)
			if err == nil || res == nil || res.Success {
				t.Fatalf("expected vhost.write to fail for outside log path %q", missingPath)
			}

			if exec.nginxTestCalls != 1 {
				t.Errorf("expected nginx -t to be called exactly ONCE (no retry), got %d", exec.nginxTestCalls)
			}
			if exec.reloadCalls != 0 {
				t.Errorf("expected nginx reload not to be called, got %d", exec.reloadCalls)
			}

			if _, lstatErr := os.Lstat(checkOutsidePath); !os.IsNotExist(lstatErr) {
				t.Errorf("expected outside path %s NOT to be created (lstat err=%v)", checkOutsidePath, lstatErr)
			}
			if _, statErr := os.Stat(filepath.Join(availDir, "alice.example.com.conf")); !os.IsNotExist(statErr) {
				t.Errorf("expected available vhost file to be rolled back/removed, stat err=%v", statErr)
			}
			if _, lstatErr := os.Lstat(filepath.Join(enabledDir, "alice.example.com.conf")); !os.IsNotExist(lstatErr) {
				t.Errorf("expected enabled symlink to be rolled back/removed, lstat err=%v", lstatErr)
			}
		})
	}
}
