//go:build darwin

package main

import (
	"fmt"
	"os/exec"
	"regexp"
	"strings"
)

var macDriveRe = regexp.MustCompile(`^/dev/r?(disk[0-9]{1,3})$`)

// prepareDrive unmounts the audio CD before it is ripped: macOS mounts it (cddafs) and a ripper cannot read it while
// it is mounted. Only a real /dev/diskN or /dev/rdiskN node is touched; anything else (a test's fake drive) is left alone.
func prepareDrive(device string) error {
	m := macDriveRe.FindStringSubmatch(device)
	if m == nil {
		return nil
	}
	out, err := exec.Command("diskutil", "unmountDisk", "/dev/"+m[1]).CombinedOutput()
	if err != nil {
		return fmt.Errorf("could not unmount the disc: %s", strings.TrimSpace(string(out)))
	}
	return nil
}
