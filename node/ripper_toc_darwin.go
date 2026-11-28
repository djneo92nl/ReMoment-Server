//go:build darwin

package main

import (
	"fmt"
	"os"
	"syscall"
	"unsafe"
)

// DKIOCCDREADTOC = _IOWR('d', 100, dk_cd_read_toc_t) from <IOKit/storage/IOCDMediaBSDClient.h>; the struct is 24 bytes
// on a 64-bit Mac (format, formatAsTime, 5 reserved, address, 6 reserved, bufferLength at 14, the buffer pointer at 16),
// checked against Apple's header with a C program and a real drive (2026-11-28): the request number and the size are right.
const (
	dkiocCDReadTOC  = 0xC0186464
	cdTOCFormatTOC  = 0x02 // kCDTOCFormatTOC: the full TOC
	cdTOCAsTimeMSF  = 0x01
	tocBufferLength = 4096
)

type dkCDReadTOC struct {
	Format       uint8
	FormatAsTime uint8
	_            [5]uint8
	Address      uint8
	_            [6]uint8
	BufferLength uint16
	Buffer       unsafe.Pointer // Go aligns the pointer to offset 16, where C has it
}

// readTOC reads the TOC of the disc in `device` (the raw whole-disk node of the drive, e.g. /dev/rdisk4) with
// DKIOCCDREADTOC. It needs no privileges beyond opening the device.
func readTOC(device string) (*TOC, error) {
	f, err := os.OpenFile(device, os.O_RDONLY|syscall.O_NONBLOCK, 0)
	if err != nil {
		return nil, fmt.Errorf("open %s: %w", device, err)
	}
	defer f.Close()

	buf := make([]byte, tocBufferLength)
	req := dkCDReadTOC{Format: cdTOCFormatTOC, FormatAsTime: cdTOCAsTimeMSF, Address: 1, BufferLength: tocBufferLength, Buffer: unsafe.Pointer(&buf[0])}
	if _, _, e := syscall.Syscall(syscall.SYS_IOCTL, f.Fd(), dkiocCDReadTOC, uintptr(unsafe.Pointer(&req))); e != 0 {
		if e == syscall.ENXIO || e == syscall.EIO || e == syscall.ENODEV {
			return nil, errNoDisc
		}
		return nil, fmt.Errorf("read the TOC: %w", e)
	}
	return parseIOKitTOC(buf)
}
