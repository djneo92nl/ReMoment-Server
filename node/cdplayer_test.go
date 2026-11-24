package main

import (
	"context"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"testing"
)

var cdTarget = IcecastTarget{Host: "192.168.1.9", Port: 8000, Mount: "cd-7.mp3", Password: "s3 cret/&"}

func fakeVolumes(volumes map[string][]string) func(string) []string {
	return func(dir string) []string {
		if dir == "/Volumes" {
			var names []string
			for v := range volumes {
				names = append(names, v)
			}
			return names
		}
		return volumes[strings.TrimPrefix(dir, "/Volumes/")]
	}
}

func TestFindMountedCDPicksTheVolumeWithTheMostAudioTracks(t *testing.T) {
	list := fakeVolumes(map[string][]string{
		"Macintosh HD": {"Users", "Applications"},
		"USB stick":    {"1 Audio Track.aiff.bak", "notes.txt"},
		"Audio CD":     {"1 Audio Track.aiff", "2 Audio Track.aiff", "10 Audio Track.aiff", ".DS_Store"},
	})
	dir, tracks, err := findMountedCD(list)
	if err != nil || dir != "/Volumes/Audio CD" || len(tracks) != 3 || tracks[10] != "10 Audio Track.aiff" {
		t.Fatalf("%q %v %v", dir, tracks, err)
	}
	if _, _, err := findMountedCD(fakeVolumes(map[string][]string{"Macintosh HD": {"Users"}})); err != errNoDisc {
		t.Fatalf("no audio CD mounted: %v", err)
	}
	// A volume name with a quote or a backslash is never put in the concat list.
	bad := fakeVolumes(map[string][]string{`Evil'CD`: {"1 Audio Track.aiff"}, `Back\slash`: {"1 Audio Track.aiff"}})
	if _, _, err := findMountedCD(bad); err != errNoDisc {
		t.Fatalf("unsafe volume names are skipped: %v", err)
	}
}

func TestConcatListPlaysFromTheTrackInNumericOrder(t *testing.T) {
	tracks := map[int]string{1: "1 Audio Track.aiff", 2: "2 Audio Track.aiff", 3: "3 Audio Track.aiff", 10: "10 Audio Track.aiff"}
	got, err := concatList("/Volumes/Audio CD", tracks, 2)
	if err != nil {
		t.Fatal(err)
	}
	want := "file '/Volumes/Audio CD/2 Audio Track.aiff'\nfile '/Volumes/Audio CD/3 Audio Track.aiff'\nfile '/Volumes/Audio CD/10 Audio Track.aiff'\n"
	if got != want {
		t.Fatalf("%q", got)
	}
	if _, err := concatList("/Volumes/Audio CD", tracks, 11); err == nil {
		t.Fatal("no track from 11")
	}
	if _, err := concatList("/tmp/evil", tracks, 1); err == nil {
		t.Fatal("only /Volumes")
	}
	if _, err := concatList("/Volumes/a'b", tracks, 1); err == nil {
		t.Fatal("a quote in the path")
	}
}

func TestCDPlayCommandOnMacReadsTheConcatListAtNativeSpeed(t *testing.T) {
	tracks := map[int]string{1: "1 Audio Track.aiff", 2: "2 Audio Track.aiff"}
	c, err := cdPlayCommand("darwin", RipperConfig{FFmpeg: "/opt/homebrew/bin/ffmpeg"}, cdTarget, 2, "/Volumes/Audio CD", tracks, "")
	if err != nil {
		t.Fatal(err)
	}
	if c.Feeder != nil || !strings.Contains(c.ListBody, "2 Audio Track.aiff") || strings.Contains(c.ListBody, "1 Audio Track.aiff") {
		t.Fatalf("%+v", c)
	}
	joined := strings.Join(c.FFmpeg, " ")
	for _, want := range []string{"/opt/homebrew/bin/ffmpeg", "-re -f concat -safe 0 -i {list}", "libmp3lame", "icecast://source:s3+cret%2F%26@192.168.1.9:8000/cd-7.mp3"} {
		if !strings.Contains(joined, want) {
			t.Fatalf("missing %q in %s", want, joined)
		}
	}
}

func TestCDPlayCommandOnLinuxPipesCdparanoiaIntoFFmpeg(t *testing.T) {
	c, err := cdPlayCommand("linux", RipperConfig{}, cdTarget, 3, "", nil, "/dev/sr0")
	if err != nil {
		t.Fatal(err)
	}
	if strings.Join(c.Feeder, " ") != "cdparanoia -q -w -d /dev/sr0 3- -" {
		t.Fatalf("%v", c.Feeder)
	}
	if !strings.Contains(strings.Join(c.FFmpeg, " "), "-f wav -i pipe:0") {
		t.Fatalf("%v", c.FFmpeg)
	}
}

func TestCDPlayCommandRefusesAnythingOdd(t *testing.T) {
	bad := []IcecastTarget{
		{Host: "h", Port: 8000, Mount: "linein-7.mp3", Password: "p"},     // the line-in's mount
		{Host: "h", Port: 8000, Mount: "cd-7.mp3; rm -rf", Password: "p"}, // not a mount
		{Host: "h h", Port: 8000, Mount: "cd-7.mp3", Password: "p"},       // host
		{Host: "h", Port: 0, Mount: "cd-7.mp3", Password: "p"},            // port
		{Host: "h", Port: 8000, Mount: "cd-7.mp3", Password: ""},          // password
		{Host: "h", Port: 8000, Mount: "cd-7.mp3", Password: "a\nb"},      // password
	}
	for _, target := range bad {
		if _, err := cdPlayCommand("linux", RipperConfig{}, target, 1, "", nil, "/dev/sr0"); err == nil {
			t.Errorf("%+v must be refused", target)
		}
	}
	for _, device := range []string{"", "sr0", "/dev/../etc/passwd", "/tmp/x", "/dev/sr0; ls"} {
		if _, err := cdPlayCommand("linux", RipperConfig{}, cdTarget, 1, "", nil, device); err == nil {
			t.Errorf("device %q must be refused", device)
		}
	}
	for _, track := range []int{0, -1, 100} {
		if _, err := cdPlayCommand("linux", RipperConfig{}, cdTarget, track, "", nil, "/dev/sr0"); err == nil {
			t.Errorf("track %d must be refused", track)
		}
	}
}

// ---- the supervisor and the job ------------------------------------------------------------------------------------

type fakeCD struct {
	mu   sync.Mutex
	cmds []*cdCommand
	end  chan struct{}
	err  error
}

func (f *fakeCD) run(ctx context.Context, c *cdCommand) (bool, error) {
	f.mu.Lock()
	f.cmds = append(f.cmds, c)
	f.mu.Unlock()
	select {
	case <-ctx.Done():
		return false, nil
	case <-f.end:
		return f.err == nil, f.err
	}
}

func (f *fakeCD) count() int {
	f.mu.Lock()
	defer f.mu.Unlock()
	return len(f.cmds)
}

func TestCDPlayerReportsPlayingFinishedAndFailed(t *testing.T) {
	f := &fakeCD{end: make(chan struct{})}
	p := newCDPlayer(func(string, ...any) {})
	p.run = f.run

	p.Start(&cdCommand{Track: 3, Mount: "cd-7.mp3"})
	waitFor(t, func() bool { return f.count() == 1 })
	if !p.running() || p.roleState().Detail != "playing from track 3" {
		t.Fatalf("%+v", p.roleState())
	}

	close(f.end) // the disc plays to its end
	waitFor(t, func() bool { return !p.running() })
	if s := p.roleState(); s.State != "idle" || s.Detail != "the disc finished" {
		t.Fatalf("%+v", s)
	}

	f2 := &fakeCD{end: make(chan struct{}), err: fmt.Errorf("exit status 1: no disc")}
	p.run = f2.run
	p.Start(&cdCommand{Track: 1, Mount: "cd-7.mp3"})
	close(f2.end)
	waitFor(t, func() bool { return p.roleState().State == "error" })
	if !strings.Contains(p.roleState().Detail, "no disc") {
		t.Fatalf("%+v", p.roleState())
	}
	p.Stop()
	if p.roleState().State != "idle" {
		t.Fatalf("stop clears the error: %+v", p.roleState())
	}
}

func TestCDPlayerStartReplacesAPlayAndStopEndsIt(t *testing.T) {
	f := &fakeCD{end: make(chan struct{})}
	p := newCDPlayer(func(string, ...any) {})
	p.run = f.run
	p.Start(&cdCommand{Track: 1})
	waitFor(t, func() bool { return f.count() == 1 })
	p.Start(&cdCommand{Track: 4})
	waitFor(t, func() bool { return f.count() == 2 })
	if p.roleState().Detail != "playing from track 4" {
		t.Fatalf("%+v", p.roleState())
	}
	p.Stop()
	if p.running() {
		t.Fatal("stopped")
	}
}

func cdNode(t *testing.T, toc *TOC, f *fakeCD) *Node {
	t.Helper()
	cfg := &Config{Server: "http://192.168.1.9:8080", StateDir: t.TempDir(), Ripper: RipperConfig{Device: "auto"}}
	n := &Node{cfg: cfg}
	n.ripper = newRipper(cfg.Ripper, cfg.StateDir, func(string, ...any) {})
	n.ripper.nodes = func() []string { return []string{"/dev/rdisk3", "/dev/sr0"} }
	n.ripper.toc = func(node string) (*TOC, error) {
		if toc == nil || node != "/dev/sr0" {
			return nil, errNoDisc
		}
		return toc, nil
	}
	n.cd = newCDPlayer(func(string, ...any) {})
	n.cd.run = f.run
	return n
}

func TestCDStartJobFindsTheDiscValidatesAndPlays(t *testing.T) {
	old := cdOS
	defer func() { cdOS = old }()
	cdOS = "linux"
	f := &fakeCD{end: make(chan struct{})}
	n := cdNode(t, testTOC, f)

	params := json.RawMessage(`{"mount":"cd-7.mp3","icecast_port":8000,"source_password":"s3","track":2,"device":"/dev/evil","host":"evil"}`)
	res, err := cdStart(n, params)
	if err != nil || res["track"] != 2 || res["tracks"] != 3 {
		t.Fatalf("%v %v", res, err)
	}
	waitFor(t, func() bool { return f.count() == 1 })
	joined := strings.Join(f.cmds[0].Feeder, " ") + " | " + strings.Join(f.cmds[0].FFmpeg, " ")
	if !strings.Contains(joined, "-d /dev/sr0 2-") || strings.Contains(joined, "evil") || !strings.Contains(joined, "@192.168.1.9:8000/cd-7.mp3") {
		t.Fatalf("the drive is the node's own, the host the server's: %s", joined)
	}

	// The default is the first track; out-of-range tracks are refused.
	res, err = cdStart(n, json.RawMessage(`{"mount":"cd-7.mp3","icecast_port":8000,"source_password":"s3"}`))
	if err != nil || res["track"] != 1 {
		t.Fatalf("%v %v", res, err)
	}
	for _, track := range []string{"4", "-1", "100"} {
		if _, err := cdStart(n, json.RawMessage(`{"mount":"cd-7.mp3","icecast_port":8000,"source_password":"s3","track":`+track+`}`)); err == nil || err.Error() != "invalid_track" {
			t.Fatalf("track %s: %v", track, err)
		}
	}
	if _, err := cdStop(n, nil); err != nil || n.cd.running() {
		t.Fatalf("stop: %v", err)
	}
}

func TestCDStartJobRefusals(t *testing.T) {
	old := cdOS
	defer func() { cdOS = old }()
	cdOS = "linux"
	f := &fakeCD{end: make(chan struct{})}
	ok := json.RawMessage(`{"mount":"cd-7.mp3","icecast_port":8000,"source_password":"s3"}`)

	if _, err := cdStart(cdNode(t, nil, f), ok); err == nil || err.Error() != "no_disc" {
		t.Fatalf("no disc: %v", err)
	}
	data := &TOC{First: 1, Last: 3, Offsets: testTOC.Offsets, Leadout: 40000, Audio: false}
	if _, err := cdStart(cdNode(t, data, f), ok); err == nil || err.Error() != "not_audio" {
		t.Fatalf("data disc: %v", err)
	}
	n := cdNode(t, testTOC, f)
	if _, err := cdStart(n, json.RawMessage(`{"mount":"linein-7.mp3","icecast_port":8000,"source_password":"s"}`)); err == nil {
		t.Fatal("another source's mount must be refused")
	}
	n.ripper.busy.Lock() // a rip holds the drive
	if _, err := cdStart(n, ok); err == nil || err.Error() != "busy" {
		t.Fatalf("ripping: %v", err)
	}
	n.ripper.busy.Unlock()
	n.cfg.Ripper.Device = ""
	if _, err := cdStart(n, ok); err == nil || err.Error() != "no_drive_configured" {
		t.Fatalf("no drive: %v", err)
	}
}

func TestCDStartJobOnMacWritesTheConcatListIntoTheStateDirectory(t *testing.T) {
	old, oldList := cdOS, cdListDir
	defer func() { cdOS, cdListDir = old, oldList }()
	cdOS = "darwin"
	cdListDir = fakeVolumes(map[string][]string{"Audio CD": {"1 Audio Track.aiff", "2 Audio Track.aiff", "3 Audio Track.aiff"}})
	f := &fakeCD{end: make(chan struct{})}
	n := cdNode(t, testTOC, f)

	if _, err := cdStart(n, json.RawMessage(`{"mount":"cd-7.mp3","icecast_port":8000,"source_password":"s3","track":2}`)); err != nil {
		t.Fatal(err)
	}
	waitFor(t, func() bool { return f.count() == 1 })
	list := filepath.Join(n.cfg.StateDir, "cd", "cd-7.txt")
	b, err := os.ReadFile(list)
	if err != nil || string(b) != "file '/Volumes/Audio CD/2 Audio Track.aiff'\nfile '/Volumes/Audio CD/3 Audio Track.aiff'\n" {
		t.Fatalf("%q %v", b, err)
	}
	if !strings.Contains(strings.Join(f.cmds[0].FFmpeg, " "), "-i "+list) {
		t.Fatalf("ffmpeg must read the list: %v", f.cmds[0].FFmpeg)
	}
	if st, _ := os.Stat(list); st.Mode().Perm() != 0o600 {
		t.Fatalf("list mode %v", st.Mode())
	}
	n.cd.Stop()

	cdListDir = fakeVolumes(map[string][]string{"Macintosh HD": {"Users"}})
	if _, err := cdStart(n, json.RawMessage(`{"mount":"cd-7.mp3","icecast_port":8000,"source_password":"s3"}`)); err == nil || err.Error() != "no_disc" {
		t.Fatalf("the drive has a disc but macOS has not mounted it as an audio CD: %v", err)
	}
}

func TestARipRefusesWhileTheDiscPlaysAndTheHeartbeatShowsThePlay(t *testing.T) {
	r, api, _, _ := newTestRipper(t, "ok", testTOC)
	r.playing = func() bool { return true }
	if _, err := r.rip(api, testJob, okParams()); err == nil || err.Error() != "busy" {
		t.Fatalf("a rip while the disc plays: %v", err)
	}

	f := &fakeCD{end: make(chan struct{})}
	n := cdNode(t, testTOC, f)
	n.roles = []string{"ripper"}
	n.cd.Start(&cdCommand{Track: 2, Mount: "cd-7.mp3"})
	waitFor(t, func() bool { return f.count() == 1 })
	st := n.status()
	if st.Roles["ripper"].State != "busy" || st.Roles["ripper"].Detail != "playing from track 2" {
		t.Fatalf("%+v", st.Roles["ripper"])
	}
	n.cd.Stop()
	if got := n.status().Roles["ripper"].State; got == "busy" {
		t.Fatalf("after stop the ripper is idle again, got %s", got)
	}
}
