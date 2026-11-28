package main

import (
	"context"
	"fmt"
	"os"
	"regexp"
	"strconv"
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
	if !strings.Contains(joined, "-f\x00flac\x00/work/02 - Focus Shift.flac\x00-vn\x00-c:a\x00pcm_s16le\x00-f\x00md5\x00-") {
		t.Errorf("the FLAC is written, then the md5 of the same decoded audio goes to stdout: %v", argv)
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

var partRe = regexp.MustCompile(`\.read(\d+)-(\d+)\.part$`)

// ffmpegStub stands in for ffmpeg: it writes the part file (a FLAC magic and nothing else, which the tag check reports as
// unreadable, a warning, not an error) and prints the md5 of "the decoded audio": `reads[track]` gives the md5 of read 1,
// 2, ... of that track; a track not listed reads the same every time. `calls` records "track:read".
func ffmpegStub(calls *[]string, reads map[int][]string) runCmd {
	return func(ctx context.Context, argv []string, dir string, onLine func(string)) (string, error) {
		var dst string
		for i, a := range argv {
			if a == "-f" && i+2 < len(argv) && argv[i+1] == "flac" {
				dst = argv[i+2]
			}
		}
		if dst == "" && strings.Contains(strings.Join(argv, " "), "-f null -") {
			*calls = append(*calls, "flush") // a read of another track into nowhere, to empty the drive's cache
			return "", nil
		}
		m := partRe.FindStringSubmatch(dst)
		if m == nil {
			return "", fmt.Errorf("the stub expects a .readN-NN.part file, got %q", dst)
		}
		read, _ := strconv.Atoi(m[1])
		track, _ := strconv.Atoi(m[2])
		*calls = append(*calls, fmt.Sprintf("%d:%d", track, read))
		sum := fmt.Sprintf("same-%d", track)
		if seq, ok := reads[track]; ok && read <= len(seq) {
			sum = seq[read-1]
		}
		onLine("MD5=" + sum)
		return "", os.WriteFile(dst, []byte("fLaC"+sum), 0o600)
	}
}

func TestVerifiedReadWantsTwoIdenticalReads(t *testing.T) {
	cases := []struct {
		md5s     []string
		keep     int
		verified bool
	}{
		{[]string{"a", "a"}, 0, true},           // the usual case: two reads, alike
		{[]string{"a", "b", "b"}, 1, true},      // the first read had an error
		{[]string{"a", "b", "c", "b"}, 1, true}, // two errors, then a match
		{[]string{"a", "b", "c"}, 2, false},     // nothing repeats: the last one is kept
		{[]string{"a", "b", "a", "c"}, 0, true}, // a match with a read that was not the last
		{[]string{"x"}, 0, false},               // one read is never verified
		{[]string{"", ""}, 1, false},            // an empty md5 (ffmpeg printed nothing) never counts
	}
	for _, c := range cases {
		keep, verified := verifiedRead(c.md5s)
		if keep != c.keep || verified != c.verified {
			t.Errorf("%v: got keep %d verified %v, want %d %v", c.md5s, keep, verified, c.keep, c.verified)
		}
	}
	if keep, ok := verifiedRead([]string{"a", "b", "b", "c", "c", "c"}); !ok || keep != 1 {
		t.Errorf("the first pair to match wins: %d %v", keep, ok)
	}
}

func TestMaxReads(t *testing.T) {
	if maxReads(RipperConfig{}) != 8 || maxReads(RipperConfig{Retries: 3}) != 5 {
		t.Fatalf("%d %d", maxReads(RipperConfig{}), maxReads(RipperConfig{Retries: 3}))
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
	r.run = ffmpegStub(&calls, map[int][]string{1: {"glitch", "good", "good"}})
	prepared := false
	r.prepare = func(string) error { prepared = true; return nil }

	res, err := r.rip(api, testJob, okParams())
	if err != nil {
		t.Fatal(err)
	}
	if prepared {
		t.Fatal("the ffmpeg engine reads the mounted disc: it must not be unmounted")
	}
	// The whole disc is read once and then again, so the second read of a track comes after the other tracks; track 1
	// read wrong the first time and gets a third read in a third pass (no flush needed: track 3 was read just before).
	if strings.Join(calls, ",") != "1:1,2:1,3:1,1:2,2:2,3:2,1:3" {
		t.Fatalf("reads %v", calls)
	}
	if strings.Join(srv.uploads, ",") != "01 - Fiction.flac,02 - Focus Shift.flac,03 - Terminus.flac" {
		t.Fatalf("uploads %v (only the verified files, under their final names)", srv.uploads)
	}
	if res["tracks"] != 3 || !strings.Contains(res["log"].(string), "engine: ffmpeg") {
		t.Fatalf("result %v", res)
	}
	var warned bool
	for _, w := range res["warnings"].([]string) {
		warned = warned || strings.Contains(w, "AccurateRip")
		if strings.Contains(w, "no two of") {
			t.Fatalf("every track was verified, no per-track warning expected: %v", res["warnings"])
		}
	}
	if !warned {
		t.Fatalf("the rip says it has no AccurateRip check: %v", res["warnings"])
	}
	if !strings.Contains(res["log"].(string), "track 1: 01 - Fiction.flac (3 reads, two identical)") {
		t.Fatalf("the log shows how many reads: %v", res["log"])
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
	r.run = ffmpegStub(&calls, nil)
	if _, err := r.rip(api, testJob, okParams()); err == nil || !strings.Contains(err.Error(), "no_disc") {
		t.Fatalf("not mounted: %v", err)
	}

	cdListDir = fakeVolumes(map[string][]string{"Fiction": {".TOC.plist", "1 Fiction.aiff", "3 Terminus.aiff"}})
	r2, api2, _, _ := newTestRipper(t, "ok", testTOC)
	r2.run = ffmpegStub(&calls, nil)
	if _, err := r2.rip(api2, testJob, okParams()); err == nil || !strings.Contains(err.Error(), "no track 2") {
		t.Fatalf("a track missing on the mounted disc: %v", err)
	}
	if len(calls) != 0 {
		t.Fatalf("nothing is converted when the disc is incomplete: %v", calls)
	}
}

func TestATrackThatNeverReadTwiceTheSameIsKeptAndWarnedAbout(t *testing.T) {
	oldOS, oldLook, oldList := ripperOS, lookPath, cdListDir
	defer func() { ripperOS, lookPath, cdListDir = oldOS, oldLook, oldList }()
	ripperOS = "darwin"
	lookPath = func(string) (string, error) { return "", fmt.Errorf("no cyanrip") }
	cdListDir = fakeVolumes(map[string][]string{"Fiction": {".TOC.plist", "1 Fiction.aiff", "2 Focus Shift.aiff", "3 Terminus.aiff"}})

	r, api, srv, _ := newTestRipper(t, "ok", testTOC)
	r.cfg.Retries = 2 // at most four reads of a track
	var calls []string
	r.run = ffmpegStub(&calls, map[int][]string{2: {"a", "b", "c", "d"}})

	res, err := r.rip(api, testJob, okParams())
	if err != nil {
		t.Fatal(err)
	}
	// Track 2 is read in every pass; when it is the only one left and was the track read last, another track is read
	// into nowhere first (the flush), so its reads are never served from the drive's cache.
	if strings.Join(calls, ",") != "1:1,2:1,3:1,1:2,2:2,3:2,2:3,flush,2:4" {
		t.Fatalf("track 2 is read four times and then given up on: %v", calls)
	}
	if len(srv.uploads) != 3 {
		t.Fatalf("the unverified track is still uploaded, with a warning: %v", srv.uploads)
	}
	var found bool
	for _, w := range res["warnings"].([]string) {
		found = found || strings.Contains(w, "track 2: no two of 4 reads were identical")
	}
	if !found {
		t.Fatalf("the track that never read the same twice is named in the warnings: %v", res["warnings"])
	}
}

func TestAFlushRunsOnlyBeforeAnImmediateRereadAndReadsAnotherTrack(t *testing.T) {
	oldOS, oldLook, oldList := ripperOS, lookPath, cdListDir
	defer func() { ripperOS, lookPath, cdListDir = oldOS, oldLook, oldList }()
	ripperOS = "darwin"
	lookPath = func(string) (string, error) { return "", fmt.Errorf("no cyanrip") }
	cdListDir = fakeVolumes(map[string][]string{"Fiction": {".TOC.plist", "1 Fiction.aiff", "2 Focus Shift.aiff", "3 Terminus.aiff"}})

	r, api, _, _ := newTestRipper(t, "ok", testTOC)
	var argvs [][]string
	var calls []string
	stub := ffmpegStub(&calls, map[int][]string{3: {"a", "b", "c"}}) // track 3 is last, so it is also read right after itself
	r.run = func(ctx context.Context, argv []string, dir string, onLine func(string)) (string, error) {
		argvs = append(argvs, argv)
		return stub(ctx, argv, dir, onLine)
	}
	if _, err := r.rip(api, testJob, okParams()); err != nil {
		t.Fatal(err)
	}
	// Two passes read every track; track 3 disagrees (a, b), then it is the only one left and was read last, so every
	// further read of it is preceded by a flush: c, then two identical reads (the stub repeats "same-3") end it.
	if got := strings.Join(calls, ","); got != "1:1,2:1,3:1,1:2,2:2,3:2,flush,3:3,flush,3:4,flush,3:5" {
		t.Fatalf("%v", calls)
	}
	for _, argv := range argvs {
		if joined := strings.Join(argv, " "); strings.Contains(joined, "-f null -") {
			if !strings.Contains(joined, "-t 30") || strings.Contains(joined, "3 Terminus") {
				t.Fatalf("the flush reads 30 s of a track other than the one about to be read again: %s", joined)
			}
		}
	}
}
