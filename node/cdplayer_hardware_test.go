package main

import (
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"
)

// TestCDPlayerOnARealDisc plays a mounted audio CD through the node's own playlist code into a local MP3 instead of
// Icecast. Skipped unless CD_HARDWARE=1 and a disc is mounted (macOS): `CD_HARDWARE=1 go test -run RealDisc -v`.
func TestCDPlayerOnARealDisc(t *testing.T) {
	if os.Getenv("CD_HARDWARE") != "1" {
		t.Skip("set CD_HARDWARE=1 with an audio CD in the drive")
	}
	dir, tracks, err := findMountedCD(listDir)
	if err != nil {
		t.Fatalf("no audio CD mounted under /Volumes: %v", err)
	}
	t.Logf("disc %q with %d tracks", dir, len(tracks))

	// From the track before the first one with an apostrophe or other awkward character, so the quoting and a track
	// boundary are both exercised; else from track 1.
	from := 1
	for n, name := range tracks {
		if strings.ContainsAny(name, "'\\\"") && n > 1 {
			from = n - 1
			t.Logf("starting at track %d, before track %d (%q)", from, n, name)
			break
		}
	}
	list, err := concatList(dir, tracks, from)
	if err != nil {
		t.Fatal(err)
	}
	listFile := filepath.Join(t.TempDir(), "list.txt")
	if err := os.WriteFile(listFile, []byte(list), 0o600); err != nil {
		t.Fatal(err)
	}
	out := filepath.Join(t.TempDir(), "out.mp3")
	// Seek to 20 s before the end of the first listed track so the 40 s that follow cross into the next one.
	seek := os.Getenv("CD_SEEK")
	if seek == "" {
		seek = "0"
	}
	cmd := exec.Command("ffmpeg", "-nostdin", "-hide_banner", "-loglevel", "error", "-f", "concat", "-safe", "0", "-ss", seek, "-i", listFile,
		"-t", "40", "-vn", "-ac", "2", "-c:a", "libmp3lame", "-b:a", "192k", "-ar", "44100", "-f", "mp3", out)
	if b, err := cmd.CombinedOutput(); err != nil {
		t.Fatalf("ffmpeg: %v\n%s\nlist:\n%s", err, b, list)
	}
	st, err := os.Stat(out)
	if err != nil || st.Size() < 500_000 {
		t.Fatalf("expected about 40 s of 192 kbit/s MP3 (~960 kB), got %v %v", st, err)
	}
	t.Logf("wrote %d bytes (40 s at 192 kbit/s is about 960000)", st.Size())
	if keep := os.Getenv("CD_KEEP"); keep != "" {
		b, _ := os.ReadFile(out)
		os.WriteFile(keep, b, 0o644)
	}
}
