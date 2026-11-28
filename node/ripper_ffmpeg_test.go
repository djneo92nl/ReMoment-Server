package main

import (
	"context"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestRipEngineIsCyanripExceptOnAMacWithoutOne(t *testing.T) {
	oldOS, oldLook := ripperOS, lookPath
	defer func() { ripperOS, lookPath = oldOS, oldLook }()
	missing := func(string) (string, error) { return "", fmt.Errorf("not found") }
	found := func(p string) (string, error) { return "/usr/local/bin/" + p, nil }

	ripperOS, lookPath = "darwin", missing
	if got := ripEngine(RipperConfig{}); got != engineFFmpeg {
		t.Fatalf("a Mac without cyanrip rips with ffmpeg, got %s", got)
	}
	lookPath = found
	if got := ripEngine(RipperConfig{}); got != engineCyanrip {
		t.Fatalf("a Mac with cyanrip uses it, got %s", got)
	}
	ripperOS, lookPath = "linux", missing
	if got := ripEngine(RipperConfig{}); got != engineCyanrip {
		t.Fatalf("Linux is cyanrip (and fails clearly without it), got %s", got)
	}
	// An explicit engine wins everywhere.
	ripperOS, lookPath = "darwin", found
	if got := ripEngine(RipperConfig{Engine: "ffmpeg"}); got != engineFFmpeg {
		t.Fatalf("explicit ffmpeg, got %s", got)
	}
	ripperOS, lookPath = "darwin", missing
	if got := ripEngine(RipperConfig{Engine: "cyanrip"}); got != engineCyanrip {
		t.Fatalf("explicit cyanrip, got %s", got)
	}
}

func TestTrackFileNamesAreSafeAndNumbered(t *testing.T) {
	cases := map[string]string{
		"Uprising": "01 - Uprising.flac",
		"Exogenesis: Symphony Part 2 (Cross-Pollination)": "01 - Exogenesis_ Symphony Part 2 (Cross-Pollination).flac",
		"AC/DC \"Live\"":             "01 - AC_DC _Live_.flac",
		"../../etc/passwd":           "01 - _.._etc_passwd.flac",
		"  .hidden":                  "01 - hidden.flac",
		"":                           "01 - track.flac",
		"bad\nname\x00":              "01 - bad_name_.flac",
		"Mon Cœur S'Ouvre À Ta Voix": "01 - Mon Cœur S'Ouvre À Ta Voix.flac",
	}
	for title, want := range cases {
		if got := trackFileName(1, title); got != want {
			t.Errorf("%q: got %q, want %q", title, got, want)
		}
		if strings.ContainsAny(trackFileName(1, title), "/\\") {
			t.Errorf("%q: a path separator in the file name", title)
		}
	}
	if long := trackFileName(7, strings.Repeat("é", 300)); len([]rune(long)) > 140 || !strings.HasPrefix(long, "07 - ") {
		t.Errorf("long names are cut: %d runes", len([]rune(long)))
	}
}

func TestFFmpegRipArgsCarryTheSameTagsAsCyanripAndNoShell(t *testing.T) {
	p := okParams()
	artist := "Guest"
	p.Meta.Tracks[1].Artist = &artist
	argv := ffmpegRipArgs(RipperConfig{FFmpeg: "/opt/homebrew/bin/ffmpeg"}, p, 2, "/Volumes/Disc/2 Focus Shift.aiff", "/work/02 - Focus Shift.flac")
	joined := strings.Join(argv, "\x00")
	for _, want := range []string{"/opt/homebrew/bin/ffmpeg", "-i\x00/Volumes/Disc/2 Focus Shift.aiff", "-vn", "-c:a\x00flac", "-sample_fmt\x00s16",
		"-metadata\x00album=Fiction", "-metadata\x00album_artist=Dark Tranquillity", "-metadata\x00artist=Guest", "-metadata\x00title=Focus Shift",
		"-metadata\x00tracknumber=2", "-metadata\x00tracktotal=3", "-metadata\x00date=2005", "-metadata\x00barcode=0602537531159",
		"-metadata\x00MUSICBRAINZ_ALBUMID=" + strings.ToLower(testRelease)} {
		if !strings.Contains(joined, want) {
			t.Errorf("missing %q in %q", want, argv)
		}
	}
	if argv[len(argv)-1] != "/work/02 - Focus Shift.flac" {
		t.Errorf("the output file is last: %v", argv)
	}
	if strings.Contains(joined, "label=") || strings.Contains(joined, "catalognumber=") {
		t.Errorf("empty tags are left out: %q", argv)
	}
	// The default artist is the album's.
	first := strings.Join(ffmpegRipArgs(RipperConfig{}, p, 1, "a", "b"), "\x00")
	if !strings.Contains(first, "-metadata\x00artist=Dark Tranquillity") || !strings.HasPrefix(first, "ffmpeg\x00") {
		t.Errorf("%q", first)
	}
}

// ffmpegStub stands in for ffmpeg: it records the track it was asked for and writes the output file (a FLAC magic and
// nothing else, which the tag check reports as unreadable, a warning, not an error).
func ffmpegStub(calls *[]string) runCmd {
	return func(ctx context.Context, argv []string, dir string, onLine func(string)) (string, error) {
		dst := argv[len(argv)-1]
		*calls = append(*calls, filepath.Base(dst))
		return "", os.WriteFile(dst, []byte("fLaC"), 0o600)
	}
}

func TestTheFFmpegEngineRipsTheMountedDiscWithoutUnmountingIt(t *testing.T) {
	oldOS, oldLook, oldList := ripperOS, lookPath, cdListDir
	defer func() { ripperOS, lookPath, cdListDir = oldOS, oldLook, oldList }()
	ripperOS = "darwin"
	lookPath = func(string) (string, error) { return "", fmt.Errorf("no cyanrip") }
	cdListDir = fakeVolumes(map[string][]string{
		"Macintosh HD": {"Users"},
		"Fiction":      {".TOC.plist", "1 Fiction.aiff", "2 Focus Shift.aiff", "3 Terminus.aiff"},
	})

	r, api, srv, temp := newTestRipper(t, "ok", testTOC)
	var calls []string
	r.run = ffmpegStub(&calls)
	prepared := false
	r.prepare = func(string) error { prepared = true; return nil }

	res, err := r.rip(api, testJob, okParams())
	if err != nil {
		t.Fatal(err)
	}
	if prepared {
		t.Fatal("the ffmpeg engine reads the mounted disc: it must not be unmounted")
	}
	if strings.Join(calls, ",") != "01 - Fiction.flac,02 - Focus Shift.flac,03 - Terminus.flac" {
		t.Fatalf("ffmpeg ran for %v", calls)
	}
	if strings.Join(srv.uploads, ",") != strings.Join(calls, ",") {
		t.Fatalf("uploads %v", srv.uploads)
	}
	if res["tracks"] != 3 || !strings.Contains(res["log"].(string), "engine: ffmpeg") {
		t.Fatalf("result %v", res)
	}
	var warned bool
	for _, w := range res["warnings"].([]string) {
		warned = warned || strings.Contains(w, "AccurateRip")
	}
	if !warned {
		t.Fatalf("an unverified rip says so: %v", res["warnings"])
	}
	if es := entries(t, temp); len(es) != 0 {
		t.Fatalf("the temp directory is cleaned up, left %v", es)
	}
}

func TestTheFFmpegEngineRefusesADiscThatIsNotMountedOrIncomplete(t *testing.T) {
	oldOS, oldLook, oldList := ripperOS, lookPath, cdListDir
	defer func() { ripperOS, lookPath, cdListDir = oldOS, oldLook, oldList }()
	ripperOS = "darwin"
	lookPath = func(string) (string, error) { return "", fmt.Errorf("no cyanrip") }

	cdListDir = fakeVolumes(map[string][]string{"Macintosh HD": {"Users"}})
	r, api, _, _ := newTestRipper(t, "ok", testTOC)
	var calls []string
	r.run = ffmpegStub(&calls)
	if _, err := r.rip(api, testJob, okParams()); err == nil || !strings.Contains(err.Error(), "no_disc") {
		t.Fatalf("not mounted: %v", err)
	}

	cdListDir = fakeVolumes(map[string][]string{"Fiction": {".TOC.plist", "1 Fiction.aiff", "3 Terminus.aiff"}})
	r2, api2, _, _ := newTestRipper(t, "ok", testTOC)
	r2.run = ffmpegStub(&calls)
	if _, err := r2.rip(api2, testJob, okParams()); err == nil || !strings.Contains(err.Error(), "no track 2") {
		t.Fatalf("a track missing on the mounted disc: %v", err)
	}
	if len(calls) != 0 {
		t.Fatalf("nothing is converted when the disc is incomplete: %v", calls)
	}
}
