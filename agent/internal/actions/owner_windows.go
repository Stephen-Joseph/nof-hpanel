//go:build windows

package actions

import "os"

func extractFileOwner(info os.FileInfo) (uid, gid int, ok bool) {
	return 0, 0, false
}
