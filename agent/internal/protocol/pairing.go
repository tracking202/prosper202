package protocol

import "regexp"

// pairingPattern is a code as the control plane shows it, once. Whether it is
// open is the control plane's to say; its key comes with the answer.
var pairingPattern = regexp.MustCompile(`\Ap202pair_[A-Za-z0-9_-]{43}\z`)

// IsPairingCode keeps something else that was pasted from being sent.
func IsPairingCode(code string) bool { return pairingPattern.MatchString(code) }
