package main

import (
	"encoding/binary"
	"fmt"
)

// The full TOC of a disc as macOS reports it (DKIOCCDREADTOC with kCDTOCFormatTOC, <IOKit/storage/IOCDTypes.h>):
// a CDTOC header (length big-endian, first and last session) followed by 11-byte CDTOCDescriptors:
//
//	session, control(low nibble)|adr(high nibble), tno, point, address(M,S,F), zero, p(M,S,F)
//
// `point` 1..99 is a track whose start is in `p`; 0xA0 holds the first track number in p.minute, 0xA1 the last in
// p.minute, 0xA2 the lead-out start in `p`. MSF is absolute, i.e. already counted from the start of the disc with the
// two seconds of pregap, which is the unit MusicBrainz uses, so offset = (minute*60 + second)*75 + frame. Pure, so it
// is tested with synthetic buffers on any OS; the ioctl that fills the buffer is in ripper_toc_darwin.go.
const (
	iokitTOCHeader     = 4
	iokitDescriptorLen = 11
	pointFirstTrack    = 0xA0
	pointLastTrack     = 0xA1
	pointLeadout       = 0xA2
)

func msfFrames(minute, second, frame byte) int {
	return (int(minute)*60+int(second))*75 + int(frame)
}

// parseIOKitTOC turns the buffer into a TOC. It reads the first session only and refuses anything that is not a
// sane audio TOC (the caller still checks `valid()`), so a short or odd buffer is an error, never a panic.
func parseIOKitTOC(buf []byte) (*TOC, error) {
	if len(buf) < iokitTOCHeader {
		return nil, fmt.Errorf("TOC buffer too short")
	}
	length := int(binary.BigEndian.Uint16(buf[0:2])) + 2 // the length field does not count itself
	if length > len(buf) {
		length = len(buf)
	}
	if length < iokitTOCHeader+iokitDescriptorLen {
		return nil, errNoDisc
	}

	t := &TOC{Audio: true}
	tracks := map[int]int{}
	haveFirst, haveLast, haveLeadout := false, false, false
	for off := iokitTOCHeader; off+iokitDescriptorLen <= length; off += iokitDescriptorLen {
		d := buf[off : off+iokitDescriptorLen]
		session, control, point := d[0], d[1]&0x0F, d[3]
		if session != 1 {
			continue
		}
		minute, second, frame := d[8], d[9], d[10]
		switch {
		case point == pointFirstTrack:
			t.First, haveFirst = int(minute), true
		case point == pointLastTrack:
			t.Last, haveLast = int(minute), true
		case point == pointLeadout:
			t.Leadout, haveLeadout = msfFrames(minute, second, frame), true
		case point >= 1 && point <= 99:
			tracks[int(point)] = msfFrames(minute, second, frame)
			if control&0x4 != 0 { // control bit 2: a data track
				t.Audio = false
			}
		}
	}
	if !haveFirst || !haveLast || !haveLeadout {
		return nil, fmt.Errorf("TOC without first, last or lead-out")
	}
	for n := t.First; n <= t.Last; n++ {
		off, ok := tracks[n]
		if !ok {
			return nil, fmt.Errorf("TOC lacks track %d", n)
		}
		t.Offsets = append(t.Offsets, off)
	}
	return t, nil
}
