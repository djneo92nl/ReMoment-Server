package main

import (
	"path/filepath"
	"regexp"
	"runtime"
	"sort"
)

var (
	macDiskNodeRe = regexp.MustCompile(`^/dev/rdisk[0-9]{1,3}$`) // the raw whole-disk node, not a slice (rdisk4s1)
	sr0NodeRe     = regexp.MustCompile(`^/dev/sr[0-9]{1,2}$`)
)

// driveNodes lists the device nodes the "auto" drive tries: the raw whole-disk nodes on a Mac, /dev/sr* on Linux.
// Most of the Mac's nodes are not CD drives; findDisc skips what cannot be read.
func driveNodes() []string {
	var pattern string
	var re *regexp.Regexp
	switch runtime.GOOS {
	case "darwin":
		pattern, re = "/dev/rdisk[0-9]*", macDiskNodeRe
	case "linux":
		pattern, re = "/dev/sr[0-9]*", sr0NodeRe
	default:
		return nil
	}
	matches, _ := filepath.Glob(pattern)
	var nodes []string
	for _, m := range matches {
		if re.MatchString(m) {
			nodes = append(nodes, m)
		}
	}
	sort.Strings(nodes)
	return nodes
}
