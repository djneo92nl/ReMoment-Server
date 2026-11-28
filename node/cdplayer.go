package main

import (
	"context"
	"encoding/json"
	"fmt"
	"net/url"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"runtime"
	"sort"
	"strconv"
	"strings"
	"sync"
)

// CD player (docs/architecture/node-ripper.md, "CD player"): the disc in the node's drive as a stream source, like the
// line-in. The node plays the disc from a track to the end with ffmpeg and pushes MP3 to the server's Icecast mount
// `cd-<node id>.mp3`, which a speaker with `stream_url` plays. It uses the `ripper` role's drive (config `ripper`):
// one drive, so playing and ripping exclude each other. Nothing here has run against a drive.
//
//   - macOS reads the audio CD where macOS mounted it: /Volumes/<name>/<n> Audio Track.aiff.
//   - Linux pipes `cdparanoia -q -w -d <device> <track>- -` into ffmpeg.

// cdOS is the OS the disc is played for: the one running, except in tests that pin it.
var cdOS = runtime.GOOS

var (
	cdMountRe = regexp.MustCompile(`^cd-[0-9]{1,9}\.mp3$`)
	// aiffTrackRe is a track file of a mounted audio CD: "<n> <title>.aiff" (the title comes from the disc's data, or is
	// "Audio Track" when there is none). Seen on a real disc: "8 I Belong To You (+ Mon Cœur S'Ouvre À Ta Voix).aiff".
	aiffTrackRe = regexp.MustCompile(`^([0-9]{1,2}) (.{1,200})\.aiff$`)
	// volumePathRe is a mounted volume's directory. Quotes are fine (they are escaped in the concat list); control
	// characters and newlines are not, since the path ends up in ffmpeg's concat list.
	volumePathRe = regexp.MustCompile(`^/Volumes/[^\x00-\x1f\x7f]{1,200}$`)
	controlRe    = regexp.MustCompile(`[\x00-\x1f\x7f]`)
)

// cdCommand is what a track start runs: for Linux a feeder (cdparanoia) whose output goes into ffmpeg, for macOS only
// ffmpeg reading a concat list file.
type cdCommand struct {
	Feeder   []string
	FFmpeg   []string
	ListFile string // macOS: the concat list the ffmpeg command reads (written by the caller before the start)
	ListBody string
	Track    int
	Mount    string
}

// cdMarker is the file macOS puts in the root of a mounted audio CD (the disc's TOC): what tells a CD from a folder of aiff files.
const cdMarker = ".TOC.plist"

// macAudioTracks reads a mounted audio CD's directory listing: track number -> file name, only for names macOS gives
// audio tracks ("3 Undisclosed Desires.aiff"). A name with a control character is skipped.
func macAudioTracks(names []string) map[int]string {
	tracks := map[int]string{}
	for _, name := range names {
		if controlRe.MatchString(name) {
			continue
		}
		if m := aiffTrackRe.FindStringSubmatch(name); m != nil {
			n, _ := strconv.Atoi(m[1])
			tracks[n] = name
		}
	}
	return tracks
}

// findMountedCD returns the volume under /Volumes that is an audio CD (it has the `.TOC.plist` and audio track files;
// with more than one, the one with the most tracks), and its tracks. `list` lists a directory (os.ReadDir in the real
// node, a fake in tests).
func findMountedCD(list func(dir string) []string) (string, map[int]string, error) {
	var bestDir string
	var best map[int]string
	for _, vol := range list("/Volumes") {
		dir := "/Volumes/" + vol
		if !volumePathRe.MatchString(dir) {
			continue
		}
		entries := list(dir)
		hasMarker := false
		for _, e := range entries {
			if e == cdMarker {
				hasMarker = true
			}
		}
		if !hasMarker {
			continue
		}
		if tracks := macAudioTracks(entries); len(tracks) > len(best) {
			bestDir, best = dir, tracks
		}
	}
	if best == nil {
		return "", nil, errNoDisc
	}
	return bestDir, best, nil
}

// concatList is the ffmpeg concat demuxer list that plays the tracks from `from` to the last, in order.
func concatList(dir string, tracks map[int]string, from int) (string, error) {
	if !volumePathRe.MatchString(dir) {
		return "", fmt.Errorf("invalid_volume")
	}
	var numbers []int
	for n := range tracks {
		if n >= from {
			numbers = append(numbers, n)
		}
	}
	if len(numbers) == 0 {
		return "", fmt.Errorf("invalid_track")
	}
	sort.Ints(numbers)
	var b strings.Builder
	for _, n := range numbers {
		fmt.Fprintf(&b, "file '%s'\n", concatQuote(dir+"/"+tracks[n]))
	}
	return b.String(), nil
}

// concatQuote escapes a path for the inside of a single-quoted ffmpeg concat entry: a quote is closed, escaped and
// reopened (`'\”`); everything else, backslashes included, is literal there.
func concatQuote(path string) string { return strings.ReplaceAll(path, "'", `'\''`) }

func validCDTarget(t IcecastTarget) error {
	if !cdMountRe.MatchString(t.Mount) {
		return fmt.Errorf("invalid_mount")
	}
	if !hostRe.MatchString(t.Host) || t.Port < 1 || t.Port > 65535 {
		return fmt.Errorf("invalid_target")
	}
	if t.Password == "" || len(t.Password) > 200 || strings.ContainsAny(t.Password, "\r\n\x00") {
		return fmt.Errorf("invalid_password")
	}
	return nil
}

// ffmpegToIcecast is the encode half: read at native speed (a disc file is read much faster than real time), MP3 to Icecast.
func ffmpegToIcecast(ffmpeg string, input []string, t IcecastTarget) []string {
	if ffmpeg == "" {
		ffmpeg = "ffmpeg"
	}
	target := fmt.Sprintf("icecast://source:%s@%s:%d/%s", url.QueryEscape(t.Password), t.Host, t.Port, t.Mount)
	argv := []string{ffmpeg, "-nostdin", "-hide_banner", "-loglevel", "error"}
	argv = append(argv, input...)
	return append(argv, "-vn", "-ac", "2", "-c:a", "libmp3lame", "-b:a", "192k", "-ar", "44100", "-f", "mp3", "-content_type", "audio/mpeg", target)
}

// cdPlayCommand builds what plays `track` to the end for the OS `goos`; pure, so it is tested without a drive.
// `dir` and `tracks` are the mounted CD (macOS), `device` is the drive node (Linux).
func cdPlayCommand(goos string, c RipperConfig, t IcecastTarget, track int, dir string, tracks map[int]string, device string) (*cdCommand, error) {
	if err := validCDTarget(t); err != nil {
		return nil, err
	}
	if track < 1 || track > 99 {
		return nil, fmt.Errorf("invalid_track")
	}
	cmd := &cdCommand{Track: track, Mount: t.Mount}
	if goos == "darwin" {
		body, err := concatList(dir, tracks, track)
		if err != nil {
			return nil, err
		}
		cmd.ListBody = body
		cmd.ListFile = "" // the caller picks the path (the node's state directory) and fills it in
		cmd.FFmpeg = ffmpegToIcecast(c.FFmpeg, []string{"-re", "-f", "concat", "-safe", "0", "-i", "{list}"}, t)
		return cmd, nil
	}
	if !driveRe.MatchString(device) {
		return nil, fmt.Errorf("invalid_device")
	}
	prog := c.Cdparanoia
	if prog == "" {
		prog = "cdparanoia"
	}
	cmd.Feeder = []string{prog, "-q", "-w", "-d", device, strconv.Itoa(track) + "-", "-"}
	cmd.FFmpeg = ffmpegToIcecast(c.FFmpeg, []string{"-f", "wav", "-i", "pipe:0"}, t)
	return cmd, nil
}

// cdRunFunc runs one play to its end; nil error with ended true means the disc played to the last track.
type cdRunFunc func(ctx context.Context, c *cdCommand) (ended bool, err error)

func execCD(ctx context.Context, c *cdCommand) (bool, error) {
	ff := exec.CommandContext(ctx, c.FFmpeg[0], c.FFmpeg[1:]...)
	var tail tailBuffer
	ff.Stderr = &tail
	var feeder *exec.Cmd
	if c.Feeder != nil {
		feeder = exec.CommandContext(ctx, c.Feeder[0], c.Feeder[1:]...)
		out, err := feeder.StdoutPipe()
		if err != nil {
			return false, err
		}
		ff.Stdin = out
		if err := feeder.Start(); err != nil {
			return false, err
		}
		defer func() { feeder.Wait() }()
	}
	err := ff.Run()
	if ctx.Err() != nil {
		return false, nil
	}
	if err != nil {
		if t := tail.String(); t != "" {
			return false, fmt.Errorf("%v: %s", err, t)
		}
		return false, err
	}
	return true, nil
}

// cdPlayer supervises the one disc playback of this node. No restart: a failed play is reported and the person
// presses play again; a disc that plays to its end is simply done.
type cdPlayer struct {
	run    cdRunFunc
	logf   func(string, ...any)
	mu     sync.Mutex
	cancel context.CancelFunc
	done   chan struct{}
	state  string
	detail string
	track  int
}

func newCDPlayer(logf func(string, ...any)) *cdPlayer {
	return &cdPlayer{run: execCD, logf: logf, state: "idle"}
}

func (p *cdPlayer) running() bool {
	p.mu.Lock()
	defer p.mu.Unlock()
	return p.cancel != nil && p.state == "busy"
}

// roleState is what the heartbeat reports for the ripper role while a disc plays or has just failed.
func (p *cdPlayer) roleState() roleState {
	p.mu.Lock()
	defer p.mu.Unlock()
	return roleState{State: p.state, Detail: p.detail}
}

// Start plays from the command's track; a play that runs is replaced.
func (p *cdPlayer) Start(c *cdCommand) {
	p.Stop()
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan struct{})
	p.mu.Lock()
	p.cancel, p.done, p.state, p.track = cancel, done, "busy", c.Track
	p.detail = "playing from track " + strconv.Itoa(c.Track)
	p.mu.Unlock()
	go func() {
		defer close(done)
		p.logf("cd: playing %s from track %d", c.Mount, c.Track)
		ended, err := p.run(ctx, c)
		if ctx.Err() != nil {
			return
		}
		p.mu.Lock()
		defer p.mu.Unlock()
		switch {
		case err != nil:
			p.state, p.detail = "error", "the disc stopped: "+err.Error()
		case ended:
			p.state, p.detail = "idle", "the disc finished"
		}
		p.cancel = nil
		p.logf("cd: %s", p.detail)
	}()
}

func (p *cdPlayer) Stop() {
	p.mu.Lock()
	cancel, done := p.cancel, p.done
	p.cancel, p.done = nil, nil
	if cancel == nil && p.state == "error" {
		p.state, p.detail = "idle", "" // a failed play is cleared by the next stop
	}
	p.mu.Unlock()
	if cancel == nil {
		return
	}
	cancel()
	<-done
	p.mu.Lock()
	p.state, p.detail = "idle", ""
	p.mu.Unlock()
}

// cdListDir lists a directory for the macOS disc lookup (tests give a fake volume list).
var cdListDir = listDir

// listDir is os.ReadDir for names only; an unreadable directory is empty.
func listDir(dir string) []string {
	entries, err := os.ReadDir(dir)
	if err != nil {
		return nil
	}
	names := make([]string, 0, len(entries))
	for _, e := range entries {
		names = append(names, e.Name())
	}
	return names
}

// cdStart is job `cd.start` (role ripper): validate the untrusted params, find the disc, play from the track.
func cdStart(n *Node, params json.RawMessage) (map[string]any, error) {
	if n.ripper == nil || n.cd == nil || n.cfg.Ripper.Device == "" {
		return nil, fmt.Errorf("no_drive_configured")
	}
	var p struct {
		Mount          string `json:"mount"`
		IcecastPort    int    `json:"icecast_port"`
		SourcePassword string `json:"source_password"`
		Track          int    `json:"track"`
	}
	if err := json.Unmarshal(params, &p); err != nil {
		return nil, fmt.Errorf("bad params: %w", err)
	}
	host, err := n.icecastHost()
	if err != nil {
		return nil, err
	}
	target := IcecastTarget{Host: host, Port: p.IcecastPort, Mount: p.Mount, Password: p.SourcePassword}
	if err := validCDTarget(target); err != nil {
		return nil, err
	}
	if n.ripper.isRipping() {
		return nil, fmt.Errorf("busy")
	}

	device, toc, err := n.ripper.resolveDrive()
	if err == errNoDisc || (err == nil && toc == nil) {
		return nil, fmt.Errorf("no_disc")
	}
	if err != nil {
		return nil, fmt.Errorf("drive_error: %v", err)
	}
	if !toc.valid() || !toc.Audio {
		return nil, fmt.Errorf("not_audio")
	}
	track := p.Track
	if track == 0 {
		track = toc.First
	}
	if track < toc.First || track > toc.Last {
		return nil, fmt.Errorf("invalid_track")
	}

	dir, tracks := "", map[int]string(nil)
	if cdOS == "darwin" {
		if dir, tracks, err = findMountedCD(cdListDir); err != nil {
			return nil, fmt.Errorf("no_disc")
		}
	}
	cmd, err := cdPlayCommand(cdOS, n.cfg.Ripper, target, track, dir, tracks, device)
	if err != nil {
		return nil, err
	}
	if cmd.ListBody != "" {
		listDirPath := filepath.Join(n.cfg.StateDir, "cd")
		if err := os.MkdirAll(listDirPath, 0o700); err != nil {
			return nil, err
		}
		cmd.ListFile = filepath.Join(listDirPath, strings.TrimSuffix(p.Mount, ".mp3")+".txt")
		if err := os.WriteFile(cmd.ListFile, []byte(cmd.ListBody), 0o600); err != nil {
			return nil, err
		}
		for i, a := range cmd.FFmpeg {
			if a == "{list}" {
				cmd.FFmpeg[i] = cmd.ListFile
			}
		}
	}
	n.cd.Start(cmd)
	return map[string]any{"state": "playing", "track": track, "tracks": toc.tracks(), "mount": p.Mount}, nil
}

func cdStop(n *Node, _ json.RawMessage) (map[string]any, error) {
	if n.cd != nil {
		n.cd.Stop()
	}
	return map[string]any{"state": "stopped"}, nil
}
