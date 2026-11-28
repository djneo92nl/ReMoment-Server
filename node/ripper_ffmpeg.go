package main

import (
	"context"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
)

// The ffmpeg engine of the ripper (docs/architecture/node-ripper.md, "ffmpeg engine"): where `cyanrip` is not available
// (macOS has no package for it) the tracks of the audio CD that macOS has mounted (`/Volumes/<disc>/<n> <title>.aiff`,
// see cdplayer.go) are converted to tagged FLAC with ffmpeg. The files then take the same way as cyanrip's: the tag
// check and the upload. The honest difference: macOS's audio CD file system reads the disc without any error detection
// or correction and there is no AccurateRip check, so the result carries a warning, and cyanrip stays the engine
// wherever it exists.

const (
	engineCyanrip = "cyanrip"
	engineFFmpeg  = "ffmpeg"
)

// lookPath finds a program on the PATH (tests replace it).
var lookPath = exec.LookPath

// ripEngine says which engine rips: the configured one, else cyanrip, except on a Mac without a cyanrip, which gets ffmpeg.
func ripEngine(c RipperConfig) string {
	switch c.Engine {
	case engineCyanrip, engineFFmpeg:
		return c.Engine
	}
	if ripperOS == "darwin" {
		prog := c.Cyanrip
		if prog == "" {
			prog = "cyanrip"
		}
		if _, err := lookPath(prog); err != nil {
			return engineFFmpeg
		}
	}
	return engineCyanrip
}

var unsafeNameRe = regexp.MustCompile(`[\x00-\x1f\x7f/\\:*?"<>|]+`)

// trackFileName is "NN - title.flac" with every character a file name should not have replaced, and a length limit
// (the extension and number stay).
func trackFileName(number int, title string) string {
	name := strings.TrimSpace(unsafeNameRe.ReplaceAllString(title, "_"))
	name = strings.TrimLeft(name, ".")
	if r := []rune(name); len(r) > 120 {
		name = string(r[:120])
	}
	if name == "" {
		name = "track"
	}
	return fmt.Sprintf("%02d - %s.flac", number, name)
}

// ffmpegRipArgs converts one track of the mounted disc to FLAC (16 bit, as on the disc) with its tags: the same ones
// cyanrip is given in ripArgs. Values go as separate arguments (never through a shell) and empty ones are left out.
func ffmpegRipArgs(c RipperConfig, p *ripParams, track int, src, dst string) []string {
	prog := c.FFmpeg
	if prog == "" {
		prog = "ffmpeg"
	}
	m := p.Meta
	title, artist := "", m.Artist
	for _, t := range m.Tracks {
		if t.Number == track {
			title = t.Title
			if t.Artist != nil && *t.Artist != "" {
				artist = *t.Artist
			}
		}
	}
	year := ""
	if m.Year != nil {
		year = strconv.Itoa(*m.Year)
	}
	argv := []string{prog, "-nostdin", "-hide_banner", "-loglevel", "error", "-y", "-i", src, "-vn", "-map_metadata", "-1",
		"-c:a", "flac", "-sample_fmt", "s16", "-compression_level", "8"}
	for _, kv := range [][2]string{
		{"album", m.Album}, {"album_artist", m.Artist}, {"artist", artist}, {"title", title},
		{"tracknumber", strconv.Itoa(track)}, {"tracktotal", strconv.Itoa(len(m.Tracks))}, {"date", year},
		{"label", m.Label}, {"catalognumber", m.CatalogueNumber}, {"barcode", m.Barcode},
		{"MUSICBRAINZ_ALBUMID", strings.ToLower(p.ReleaseMBID)}, {"discid", p.DiscID},
	} {
		if kv[1] != "" {
			argv = append(argv, "-metadata", kv[0]+"="+kv[1])
		}
	}
	return append(argv, dst)
}

// ripFFmpeg is the engine's run: every track of the disc, in order, into `work`, with a log file the way cyanrip leaves
// one. onLine gets "Ripping track N" and "track N 100%" lines (what parseRipLine reads) so the progress bar moves.
func (r *ripper) ripFFmpeg(ctx context.Context, cfg RipperConfig, p *ripParams, work string, onLine func(string)) (string, error) {
	dir, files, err := findMountedCD(cdListDir)
	if err != nil {
		return "", fmt.Errorf("no_disc: the disc is not mounted as an audio CD (macOS mounts it when it is inserted)")
	}
	var log strings.Builder
	fmt.Fprintf(&log, "engine: ffmpeg, from %s (macOS audio CD file system: no error detection, no AccurateRip)\n", dir)

	numbers := make([]int, 0, len(p.Meta.Tracks))
	for _, t := range p.Meta.Tracks {
		numbers = append(numbers, t.Number)
	}
	sort.Ints(numbers)
	for _, n := range numbers {
		if _, ok := files[n]; !ok {
			return log.String(), fmt.Errorf("incomplete: the mounted disc has no track %d", n)
		}
	}

	var tail string
	for _, n := range numbers {
		title := ""
		for _, t := range p.Meta.Tracks {
			if t.Number == n {
				title = t.Title
			}
		}
		dst := filepath.Join(work, trackFileName(n, title))
		onLine(fmt.Sprintf("Ripping track %d", n))
		out, err := r.run(ctx, ffmpegRipArgs(cfg, p, n, filepath.Join(dir, files[n]), dst), work, func(string) {})
		tail = out
		if err != nil {
			fmt.Fprintf(&log, "track %d: failed: %v\n", n, err)
			os.WriteFile(filepath.Join(work, "ffmpeg-rip.log"), []byte(log.String()), 0o600)
			return tail, err
		}
		fmt.Fprintf(&log, "track %d: %s\n", n, filepath.Base(dst))
		onLine(fmt.Sprintf("track %d 100%%", n))
	}
	os.WriteFile(filepath.Join(work, "ffmpeg-rip.log"), []byte(log.String()), 0o600)
	return tail, nil
}
