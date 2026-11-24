//go:build !darwin

package main

// prepareDrive: nothing to do off macOS (Linux does not mount an audio CD for the ripper's user).
func prepareDrive(string) error { return nil }
