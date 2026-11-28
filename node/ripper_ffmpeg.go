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
// cyanrip is given in ripArgs. Values go as separate arguments (never through a shell) and empty ones are left out. A second
// output prints the MD5 of the decoded audio (`MD5=<hex>`) so the same read that made the file can be compared with other
// reads of the track.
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
	argv = append(argv, "-f", "flac", dst)
	return append(argv, "-vn", "-c:a", "pcm_s16le", "-f", "md5", "-")
}

// maxReads is how many times a track is read at most while looking for two reads that are identical: `retries` extra
// reads when configured, else six.
func maxReads(c RipperConfig) int {
	if c.Retries > 0 {
		return c.Retries + 2
	}
	return 8
}

// verifiedRead is the choice among the reads of one track: the md5 of each in order. It returns the index of the read to
// keep and whether two reads were identical. The macOS audio CD file system reads without any error correction, so on a
// marginal disc a read can differ slightly from the next. Two identical reads are the proof that neither hit an error,
// *if* they are really two reads: a drive serves a spot it has just read from its own cache, so two reads of a track
// right after each other can repeat the same wrong data (seen on a real disc). ripFFmpeg therefore reads the whole
// disc once and then again, so the second read of a track comes after the other tracks. With no two alike (the only way
// to get here) the last read is kept.
func verifiedRead(md5s []string) (keep int, verified bool) {
	count := map[string]int{}
	for i, m := range md5s {
		if m == "" {
			continue
		}
		count[m]++
		if count[m] == 2 {
			for j := 0; j < i; j++ {
				if md5s[j] == m {
					return j, true
				}
			}
		}
	}
	best, keep := 0, len(md5s)-1
	for i, m := range md5s {
		if m != "" && count[m] >= best {
			best, keep = count[m], i
		}
	}
	return keep, false
}

// flushArgs reads a few seconds of another track into nowhere: it makes the drive drop what it cached of the track
// that is about to be read again.
func flushArgs(c RipperConfig, src string) []string {
	prog := c.FFmpeg
	if prog == "" {
		prog = "ffmpeg"
	}
	return []string{prog, "-nostdin", "-hide_banner", "-loglevel", "error", "-t", "30", "-i", src, "-vn", "-f", "null", "-"}
}

// ripFFmpeg is the engine's run: the whole disc in order into `work`, then again, and then again only for the tracks
// whose reads do not agree yet (up to maxReads in all), with a log file the way cyanrip leaves one. A track is verified
// when two of its reads are identical (verifiedRead); the reads of a track are never back to back: between two reads of
// the same track the other tracks are read, or, when only that one is left, a flush read of another track. `warns` gets
// a line for every track that never was verified. onLine gets "Ripping track N" and "track N 100%" lines (what
// parseRipLine reads) so the progress bar moves.
func (r *ripper) ripFFmpeg(ctx context.Context, cfg RipperConfig, p *ripParams, work string, onLine func(string), warns *[]string) (string, error) {
	dir, files, err := findMountedCD(cdListDir)
	if err != nil {
		return "", fmt.Errorf("no_disc: the disc is not mounted as an audio CD (macOS mounts it when it is inserted)")
	}
	var log strings.Builder
	fmt.Fprintf(&log, "engine: ffmpeg, from %s (macOS audio CD file system: no error correction; the disc is read in passes until every track has two identical reads; no AccurateRip)\n", dir)
	defer func() { os.WriteFile(filepath.Join(work, "ffmpeg-rip.log"), []byte(log.String()), 0o600) }()

	numbers := make([]int, 0, len(p.Meta.Tracks))
	titles := map[int]string{}
	for _, t := range p.Meta.Tracks {
		numbers = append(numbers, t.Number)
		titles[t.Number] = t.Title
	}
	sort.Ints(numbers)
	for _, n := range numbers {
		if _, ok := files[n]; !ok {
			return log.String(), fmt.Errorf("incomplete: the mounted disc has no track %d", n)
		}
	}

	type reads struct{ parts, sums []string }
	got := map[int]*reads{}
	done := map[int]bool{} // verified
	var tail string
	last := 0 // the track read last

	readTrack := func(n int) error {
		if last == n && len(numbers) > 1 {
			// the same track again right away: read another one first, so the drive's cache holds nothing of this one
			other := numbers[0]
			if other == n {
				other = numbers[len(numbers)-1]
			}
			if _, err := r.run(ctx, flushArgs(cfg, filepath.Join(dir, files[other])), work, func(string) {}); err != nil {
				return err
			}
		}
		rd := got[n]
		part := filepath.Join(work, fmt.Sprintf(".read%d-%02d.part", len(rd.parts)+1, n))
		sum := ""
		onLine(fmt.Sprintf("Ripping track %d", n))
		out, err := r.run(ctx, ffmpegRipArgs(cfg, p, n, filepath.Join(dir, files[n]), part), work, func(line string) {
			if v, ok := strings.CutPrefix(line, "MD5="); ok {
				sum = strings.TrimSpace(v)
			}
		})
		tail = out
		if err != nil {
			fmt.Fprintf(&log, "track %d, read %d: failed: %v\n", n, len(rd.parts)+1, err)
			return err
		}
		rd.parts, rd.sums = append(rd.parts, part), append(rd.sums, sum)
		last = n
		if _, ok := verifiedRead(rd.sums); ok {
			done[n] = true
			onLine(fmt.Sprintf("track %d 100%%", n))
		}
		return nil
	}

	for _, n := range numbers {
		got[n] = &reads{}
	}
	for pass := 1; pass <= maxReads(cfg); pass++ {
		pending := 0
		for _, n := range numbers {
			if done[n] {
				continue
			}
			pending++
			if err := readTrack(n); err != nil {
				return tail, err
			}
		}
		if pending == 0 {
			break
		}
	}

	for _, n := range numbers {
		rd := got[n]
		keep, verified := verifiedRead(rd.sums)
		final := filepath.Join(work, trackFileName(n, titles[n]))
		if err := os.Rename(rd.parts[keep], final); err != nil {
			return tail, err
		}
		for i, part := range rd.parts {
			if i != keep {
				os.Remove(part)
			}
		}
		if verified {
			fmt.Fprintf(&log, "track %d: %s (%d reads, two identical)\n", n, filepath.Base(final), len(rd.parts))
		} else {
			msg := fmt.Sprintf("track %d: no two of %d reads were identical, so it may contain read errors", n, len(rd.parts))
			fmt.Fprintf(&log, "%s (kept the last read)\n", msg)
			*warns = append(*warns, msg)
		}
	}
	return tail, nil
}
