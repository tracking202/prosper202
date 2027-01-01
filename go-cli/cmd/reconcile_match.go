package cmd

import (
	"fmt"
	"math"
	"sort"
	"strings"
	"time"
)

// The rules of `p202 reconcile`, with no request and no output in them.
// Amounts are in 0.00001 units, as the import and the ledger count them.

// Rules a finding is made by. A payout rule compares a line of the network's file with a conversion;
// a spend rule compares what the platform billed for an ad on a day with what the install holds.
const (
	ruleAmountDiffers    = "amount_differs"
	ruleNotPaid          = "not_paid"
	ruleReversedByThem   = "reversed_by_network"
	ruleDuplicateInFile  = "duplicate_in_file"
	ruleClickDiffers     = "click_differs"
	ruleCurrencyDiffers  = "currency_differs"
	ruleClickUnknown     = "click_unknown"
	ruleNotRecorded      = "not_recorded"
	ruleNotCounted       = "not_counted"
	ruleDeletedHere      = "deleted_here"
	ruleReversedHere     = "reversed_here"
	ruleUnreadable       = "unreadable_row"
	ruleSpendDiffers     = "spend_differs"
	ruleSpendNotRecorded = "spend_not_recorded"
	ruleSpendNotBilled   = "spend_not_billed"
	ruleSpendCurrency    = "spend_currency_differs"
	ruleSpendUnreadable  = "spend_unreadable_row"

	// Compared, and nothing to settle.
	ruleMatched       = "matched"
	rulePending       = "pending"
	ruleNothingOwed   = "nothing_owed"
	ruleWindowEdge    = "window_edge"
	ruleSpendMatched  = "spend_matched"
	ruleSpendDayShift = "spend_day_shift"
)

// reconcileRules is every rule in the order findings are listed, with who can settle it and what it says.
var reconcileRules = []struct {
	rule   string
	settle string // "network", "platform", "you", or "" when there is nothing to settle
	what   string
}{
	{ruleNotPaid, "network", "You recorded the sale and the network's file does not have it"},
	{ruleAmountDiffers, "network", "Both have the sale, at different amounts"},
	{ruleReversedByThem, "network", "The network reversed or refused a sale you still count"},
	{ruleDuplicateInFile, "network", "The network's file lists the sale more than once"},
	{ruleClickUnknown, "network", "The file names a click this account does not have"},
	{ruleClickDiffers, "network", "The transaction id is on another click than the file says"},
	{ruleCurrencyDiffers, "network", "The two amounts are in different currencies"},
	{ruleNotRecorded, "you", "The network reports a sale Prosper202 never recorded"},
	{ruleNotCounted, "you", "The network reports a sale Prosper202 holds and does not count"},
	{ruleDeletedHere, "you", "The network reports a sale that was deleted here"},
	{ruleReversedHere, "you", "The network still pays a sale that is reversed here"},
	{ruleUnreadable, "you", "The line could not be read, so nothing was compared"},
	{ruleSpendDiffers, "platform", "The platform billed another amount than Prosper202 holds"},
	{ruleSpendNotRecorded, "you", "The platform billed spend Prosper202 does not hold"},
	{ruleSpendNotBilled, "platform", "Prosper202 holds spend the platform's file does not have"},
	{ruleSpendCurrency, "platform", "The bill and Prosper202's figure are in different currencies"},
	{ruleSpendUnreadable, "you", "The line could not be read, so nothing was compared"},
	{ruleMatched, "", "Both have the sale at the same amount"},
	{rulePending, "", "The network has not decided the sale yet"},
	{ruleNothingOwed, "", "Neither side counts the sale"},
	{ruleWindowEdge, "", "Recorded within an hour of the window's edge, so the network may list it in the next file"},
	{ruleSpendMatched, "", "Both have the same spend"},
	{ruleSpendDayShift, "", "The days differ and the ad's total agrees: the platform's day is in another time zone"},
}

func reconcileRuleInfo(rule string) (order int, settle, what string) {
	for i, r := range reconcileRules {
		if r.rule == rule {
			return i, r.settle, r.what
		}
	}
	panic("reconcile: no rule named " + rule)
}

// Payment states a line of a network's file can be in.
const (
	statePaid    = "paid"
	statePending = "pending"
	stateUnpaid  = "unpaid"
)

// payoutStates are the words networks write in a status column, normalized as headers are.
var payoutStates = map[string]string{
	"paid": statePaid, "approved": statePaid, "confirmed": statePaid, "locked": statePaid, "payable": statePaid,
	"accepted": statePaid, "completed": statePaid, "closed": statePaid,
	"pending": statePending, "open": statePending, "hold": statePending, "on_hold": statePending, "new": statePending,
	"extended": statePending, "processing": statePending, "under_review": statePending,
	"rejected": stateUnpaid, "declined": stateUnpaid, "reversed": stateUnpaid, "cancelled": stateUnpaid, "canceled": stateUnpaid,
	"void": stateUnpaid, "voided": stateUnpaid, "invalid": stateUnpaid, "refunded": stateUnpaid, "refund": stateUnpaid,
	"chargeback": stateUnpaid, "charged_back": stateUnpaid, "denied": stateUnpaid, "disapproved": stateUnpaid,
}

// payoutLine is one line of the network's file.
type payoutLine struct {
	line     int
	subid    string
	clickID  int64 // 0 when the subid names no click
	subidWhy string
	txid     string
	units    int64
	at       int64 // unix seconds, 0 when the file has no time
	currency string
	state    string
	bad      string
}

// payoutSale is what the file says of one sale: every line with its transaction id and click.
type payoutSale struct {
	lines []payoutLine
	first payoutLine
	state string
	net   int64
}

// installSale is a conversion the install holds, with its reversals netted.
type installSale struct {
	convID     int64
	clickID    int64
	txid       string
	units      int64
	reversed   int64 // what its reversals took back, 0 or negative
	reversals  int
	currency   string
	stated     *int64
	statedIn   string
	at         int64
	clickTime  int64
	ad         string
	campaignID int64
	campaign   string
	category   int64
	deleted    bool
	undated    bool   // its time is when it was uploaded or carried in, not the sale's
	notCounted string // why it is not in the click's value, "" when it counts

	taken bool
}

func (s *installSale) net() int64 { return s.units + s.reversed }

// clickFacts is what the install answers of a click a payout line names.
type clickFacts struct {
	missing bool
	at      int64
	ad      string
}

// spendRef cites the rows of the platform's bill and of the install that a click's cost is in.
type spendRef struct {
	Lines []int  `json:"spend_lines,omitempty"`
	Day   string `json:"spend_day,omitempty"`
}

// reconcileFinding is one comparison: what the install holds, what the counterparty says, and the
// rows both came from.
type reconcileFinding struct {
	Side          string `json:"side"` // payouts or spend
	Rule          string `json:"rule"`
	Settle        string `json:"settle_with"`
	Ours          *int64 `json:"-"`
	Theirs        *int64 `json:"-"`
	Currency      string `json:"currency"`
	TheirCurrency string `json:"their_currency,omitempty"`
	Explanation   string `json:"explanation"`

	PayoutLines   []int  `json:"payout_lines,omitempty"`
	Subid         string `json:"subid,omitempty"`
	TransactionID string `json:"transaction_id,omitempty"`
	ConvID        int64  `json:"conv_id,omitempty"`
	ClickID       int64  `json:"click_id,omitempty"`
	ConvTime      int64  `json:"conv_time,omitempty"`
	TheirTime     int64  `json:"their_time,omitempty"`
	CampaignID    int64  `json:"campaign_id,omitempty"`
	Campaign      string `json:"campaign,omitempty"`
	spendRef
	AdID          string `json:"ad_id,omitempty"`
	PlatformRef   string `json:"platform_campaign_id,omitempty"`
	RecordedSpend *int64 `json:"-"`
}

// difference is ours less theirs: above 0, the counterparty reports less than the install holds.
func (f *reconcileFinding) difference() *int64 {
	if f.Ours == nil || f.Theirs == nil || (f.TheirCurrency != "" && f.TheirCurrency != f.Currency) {
		return nil
	}
	d := *f.Ours - *f.Theirs
	return &d
}

func unitsPtr(n int64) *int64 { return &n }

// payoutSales groups the readable lines into sales: lines with one transaction id on one click are
// one sale (a reversal is its own negative line), and a line without an id is a sale of its own.
func payoutSales(lines []payoutLine) []*payoutSale {
	var out []*payoutSale
	byKey := map[string]*payoutSale{}
	for _, l := range lines {
		if l.bad != "" {
			continue
		}
		if l.txid != "" {
			key := fmt.Sprintf("%d\x00%s\x00%s", l.clickID, l.currency, l.txid)
			if s, ok := byKey[key]; ok {
				s.lines = append(s.lines, l)
				continue
			}
			s := &payoutSale{lines: []payoutLine{l}}
			byKey[key] = s
			out = append(out, s)
			continue
		}
		out = append(out, &payoutSale{lines: []payoutLine{l}})
	}
	for _, s := range out {
		s.settle()
	}
	return out
}

// settle works out the sale's state and what the network owes for it. A pending line leaves the
// whole sale undecided; an unpaid one adds nothing.
func (s *payoutSale) settle() {
	s.first, s.state, s.net = s.lines[0], stateUnpaid, 0
	for _, l := range s.lines {
		switch l.state {
		case statePending:
			s.state = statePending
		case statePaid:
			if s.state == stateUnpaid {
				s.state = statePaid
			}
			s.net += l.units
		}
	}
	if s.state == statePending {
		s.net = 0
		for _, l := range s.lines {
			s.net += l.units
		}
	}
}

func (s *payoutSale) lineNumbers() []int {
	out := make([]int, len(s.lines))
	for i, l := range s.lines {
		out[i] = l.line
	}
	return out
}

// repeats is how much of the sale is its first line again: paid lines after the first with its
// amount and time.
func (s *payoutSale) repeats() int64 {
	var out int64
	for _, l := range s.lines[1:] {
		if l.state == statePaid && s.first.state == statePaid && l.units == s.first.units && l.units > 0 && l.at == s.first.at {
			out += l.units
		}
	}
	return out
}

// salePair is a sale of the file with the conversion it was matched to.
type salePair struct {
	theirs       *payoutSale
	ours         *installSale
	clickDiffers bool
	txidDiffers  bool
}

// matchSales pairs the file's sales with the install's, surest key first: the transaction id on its
// click, the transaction id alone, then the click for sales one side gave no id. Counted
// conversions are taken before uncounted ones, and those before deleted ones.
func matchSales(theirs []*payoutSale, ours []*installSale) (pairs []salePair, left []*payoutSale) {
	rank := func(s *installSale) int {
		switch {
		case s.deleted:
			return 2
		case s.notCounted != "":
			return 1
		}
		return 0
	}
	byTx, byClick := map[string][]*installSale{}, map[int64][]*installSale{}
	for _, s := range ours {
		if s.taken {
			continue
		}
		if s.txid != "" {
			byTx[s.txid] = append(byTx[s.txid], s)
		}
		byClick[s.clickID] = append(byClick[s.clickID], s)
	}
	pick := func(from []*installSale, ok func(*installSale) bool, better func(a, b *installSale) bool) *installSale {
		var best *installSale
		for _, s := range from {
			if s.taken || !ok(s) {
				continue
			}
			if best == nil || rank(s) < rank(best) || (rank(s) == rank(best) && better(s, best)) {
				best = s
			}
		}
		return best
	}
	nearest := func(at int64) func(a, b *installSale) bool {
		return func(a, b *installSale) bool {
			if at == 0 {
				return a.convID < b.convID
			}
			da, db := absUnits(a.at-at), absUnits(b.at-at)
			return da < db || (da == db && a.convID < b.convID)
		}
	}
	take := func(p salePair) {
		p.ours.taken = true
		pairs = append(pairs, p)
	}
	pass := func(in []*payoutSale, try func(*payoutSale) *salePair) (rest []*payoutSale) {
		for _, t := range in {
			if p := try(t); p != nil {
				take(*p)
				continue
			}
			rest = append(rest, t)
		}
		return rest
	}
	left = pass(theirs, func(t *payoutSale) *salePair {
		if t.first.txid == "" {
			return nil
		}
		s := pick(byTx[t.first.txid], func(s *installSale) bool { return t.first.clickID == 0 || s.clickID == t.first.clickID }, nearest(t.first.at))
		if s == nil {
			return nil
		}
		return &salePair{theirs: t, ours: s}
	})
	left = pass(left, func(t *payoutSale) *salePair {
		if t.first.txid == "" {
			return nil
		}
		s := pick(byTx[t.first.txid], func(*installSale) bool { return true }, nearest(t.first.at))
		if s == nil {
			return nil
		}
		return &salePair{theirs: t, ours: s, clickDiffers: true}
	})
	for _, sameAmount := range []bool{true, false} {
		left = pass(left, func(t *payoutSale) *salePair {
			if t.first.clickID == 0 {
				return nil
			}
			s := pick(byClick[t.first.clickID], func(s *installSale) bool {
				return (s.txid == "" || t.first.txid == "") && (!sameAmount || s.net() == t.net || s.units == t.net)
			}, nearest(t.first.at))
			if s == nil {
				return nil
			}
			return &salePair{theirs: t, ours: s}
		})
	}
	// Two ids for what can only be one sale: the click has one conversion left and the file one line.
	alone := map[int64]int{}
	for _, t := range left {
		alone[t.first.clickID]++
	}
	left = pass(left, func(t *payoutSale) *salePair {
		if t.first.clickID == 0 || alone[t.first.clickID] != 1 {
			return nil
		}
		var only *installSale
		for _, s := range byClick[t.first.clickID] {
			if s.taken || rank(s) != 0 {
				continue
			}
			if only != nil {
				return nil
			}
			only = s
		}
		if only == nil {
			return nil
		}
		return &salePair{theirs: t, ours: only, txidDiffers: true}
	})
	return pairs, left
}

func absUnits(n int64) int64 {
	if n < 0 {
		return -n
	}
	return n
}

// judgePair is the finding a matched pair makes.
func judgePair(p salePair, tolerance int64) reconcileFinding {
	t, s := p.theirs, p.ours
	f := saleFinding(t, s)
	theirs := t.net
	if t.state == stateUnpaid {
		theirs = 0
	}
	ours, currency := s.net(), s.currency
	// The amount the network stated, when the install converted it into the account's currency: what
	// its file says too, unless the file names the account's currency.
	if s.stated != nil && s.statedIn != "" && s.statedIn != s.currency && (t.first.currency == s.statedIn || t.first.currency == "") && s.reversed == 0 {
		ours, currency = *s.stated, s.statedIn
	}
	f.Currency = currency
	if t.first.currency != "" && currency != "" && t.first.currency != currency {
		f.TheirCurrency = t.first.currency
	}
	f.Theirs = unitsPtr(theirs)
	counted := ours
	if s.deleted || s.notCounted != "" {
		counted = 0
	}
	f.Ours = unitsPtr(counted)
	say := func(rule, format string, args ...interface{}) reconcileFinding {
		f.Rule = rule
		f.Explanation = fmt.Sprintf(format, args...)
		_, f.Settle, _ = reconcileRuleInfo(rule)
		return f
	}
	money := formatImportUnits
	switch {
	case t.state == statePending:
		f.Theirs = unitsPtr(t.net)
		return say(rulePending, "The network lists the sale as pending; you recorded it as conversion %d.", s.convID)
	case theirs > 0 && s.deleted:
		return say(ruleDeletedHere, "The network pays %s, and conversion %d, which recorded it, was deleted here.", money(theirs), s.convID)
	case theirs > 0 && s.notCounted != "":
		return say(ruleNotCounted, "The network pays %s, and conversion %d is not in the click's value: %s.", money(theirs), s.convID, s.notCounted)
	case theirs <= 0 && counted <= 0:
		return say(ruleNothingOwed, "Neither side counts the sale (conversion %d).", s.convID)
	case f.TheirCurrency != "":
		return say(ruleCurrencyDiffers, "The file says %s %s and conversion %d is %s %s, so the amounts were not compared.",
			money(theirs), f.TheirCurrency, s.convID, money(counted), currency)
	case theirs <= 0:
		word := "refused or reversed"
		if t.state == statePaid {
			word = "reversed"
		}
		return say(ruleReversedByThem, "The network %s the sale; you count %s for it (conversion %d).", word, money(counted), s.convID)
	case counted <= 0:
		return say(ruleReversedHere, "The network pays %s, and conversion %d was reversed here.", money(theirs), s.convID)
	}
	if absUnits(counted-theirs) > tolerance {
		if again := t.repeats(); again > 0 && absUnits(counted-(theirs-again)) <= tolerance {
			return say(ruleDuplicateInFile, "Lines %s of the file are one sale of %s listed %d times; you recorded it once (conversion %d).",
				joinInts(t.lineNumbers()), money(t.first.units), len(t.lines), s.convID)
		}
		over := ""
		if len(t.lines) > 1 {
			over = " over lines " + joinInts(t.lineNumbers())
		}
		return say(ruleAmountDiffers, "The network pays %s%s; you recorded %s (conversion %d).%s", money(theirs), over, money(counted), s.convID, txidNote(p))
	}
	if p.clickDiffers {
		return say(ruleClickDiffers, "The file puts transaction %q on %s; you recorded it on click %d (conversion %d). The amounts agree.",
			t.first.txid, subidPhrase(t.first), s.clickID, s.convID)
	}
	return say(ruleMatched, "Conversion %d, at the same amount.%s", s.convID, txidNote(p))
}

func txidNote(p salePair) string {
	if !p.txidDiffers {
		return ""
	}
	return fmt.Sprintf(" The two transaction ids differ (%q in the file, %q here); the click has no other sale.", p.theirs.first.txid, p.ours.txid)
}

func subidPhrase(l payoutLine) string {
	if l.clickID > 0 {
		return fmt.Sprintf("click %d", l.clickID)
	}
	if l.subid == "" {
		return "no click"
	}
	return fmt.Sprintf("subid %q", l.subid)
}

// saleFinding is a finding with both sides' rows named and nothing judged. Either side may be nil.
func saleFinding(t *payoutSale, s *installSale) reconcileFinding {
	f := reconcileFinding{Side: "payouts"}
	if t != nil {
		f.PayoutLines, f.Subid, f.TransactionID, f.ClickID = t.lineNumbers(), t.first.subid, t.first.txid, t.first.clickID
		f.TheirTime = t.first.at
	}
	if s != nil {
		f.ConvID, f.ClickID, f.ConvTime, f.CampaignID, f.Campaign, f.AdID = s.convID, s.clickID, s.at, s.campaignID, s.campaign, s.ad
		if s.txid != "" && f.TransactionID == "" {
			f.TransactionID = s.txid
		}
	}
	return f
}

// judgeUnmatched is the finding of a sale only the file has.
func judgeUnmatched(t *payoutSale, facts map[int64]clickFacts, earlier map[int64][]*payoutSale) reconcileFinding {
	f := saleFinding(t, nil)
	f.Ours, f.Theirs, f.Currency = unitsPtr(0), unitsPtr(t.net), t.first.currency
	money := formatImportUnits(t.net)
	say := func(rule, format string, args ...interface{}) reconcileFinding {
		f.Rule = rule
		f.Explanation = fmt.Sprintf(format, args...)
		_, f.Settle, _ = reconcileRuleInfo(rule)
		return f
	}
	click, known := facts[t.first.clickID]
	if known && !click.missing {
		f.AdID = click.ad
	}
	if t.state == stateUnpaid || (t.state == statePaid && t.net <= 0) {
		f.Theirs = unitsPtr(0)
		return say(ruleNothingOwed, "The network does not pay it, and you did not record it.")
	}
	if t.state == statePending {
		return say(rulePending, "The network lists the sale as pending; you did not record it.")
	}
	switch {
	case t.first.clickID == 0 && t.first.subid != "":
		return say(ruleClickUnknown, "The network reports %s on subid %q, which names no click of this account (%s).", money, t.first.subid, t.first.subidWhy)
	case t.first.clickID == 0:
		return say(ruleNotRecorded, "The network reports %s with no subid, and no conversion in the window has transaction id %q.", money, t.first.txid)
	case known && click.missing:
		return say(ruleClickUnknown, "The network reports %s on click %d, which this account does not have.", money, t.first.clickID)
	}
	if t.first.txid == "" {
		for _, other := range earlier[t.first.clickID] {
			if other != t && other.first.txid == "" && other.net == t.net && other.first.at == t.first.at && other.first.line < t.first.line {
				return say(ruleDuplicateInFile, "Line %d says the same as line %d: one sale of %s on click %d, listed again.", t.first.line, other.first.line, money, t.first.clickID)
			}
		}
	}
	return say(ruleNotRecorded, "The network reports %s on click %d, and the click has no such conversion.", money, t.first.clickID)
}

// judgeUnpaidSales are the findings of counted sales in the window that the file does not have.
// covers says whether a sale is one the file should have (its category's).
func judgeUnpaidSales(ours []*installSale, from, to int64, covers func(*installSale) bool) []reconcileFinding {
	const edge = int64(time.Hour / time.Second)
	var out []reconcileFinding
	for _, s := range ours {
		if s.taken || s.undated || s.deleted || s.notCounted != "" || s.net() <= 0 || s.at < from || s.at > to || !covers(s) {
			continue
		}
		f := saleFinding(nil, s)
		f.Ours, f.Theirs, f.Currency = unitsPtr(s.net()), unitsPtr(0), s.currency
		if s.at-from < edge || to-s.at < edge {
			f.Rule = ruleWindowEdge
			f.Explanation = fmt.Sprintf("You recorded %s (conversion %d) within an hour of the window's edge; the network may count it in the next period.", formatImportUnits(s.net()), s.convID)
			f.Theirs = nil
		} else {
			f.Rule = ruleNotPaid
			f.Explanation = fmt.Sprintf("You recorded %s (conversion %d) and the file has no line for it.", formatImportUnits(s.net()), s.convID)
		}
		_, f.Settle, _ = reconcileRuleInfo(f.Rule)
		out = append(out, f)
	}
	return out
}

func joinInts(ns []int) string {
	parts := make([]string, len(ns))
	for i, n := range ns {
		parts[i] = fmt.Sprint(n)
	}
	switch len(parts) {
	case 0:
		return ""
	case 1:
		return parts[0]
	}
	return strings.Join(parts[:len(parts)-1], ", ") + " and " + parts[len(parts)-1]
}

// ─── Spend ─────────────────────────────────────────────────────────────

// Levels a bill can be compared at: the finest id its file has.
const (
	levelAd       = "ad"
	levelCampaign = "campaign"
	levelDay      = "day"
)

// billLine is one line of the ad platform's file.
type billLine struct {
	line     int
	day      string
	ref      string // the ad's or campaign's id, "" at levelDay
	units    int64
	currency string
	bad      string
}

// heldSpend is what the install holds for a day: a spend ledger row, or a day's click costs.
type heldSpend struct {
	day      string
	platform string
	account  string
	campaign string
	ad       string
	currency string
	units    int64
}

func (h heldSpend) ref(level string) string {
	switch level {
	case levelAd:
		return h.ad
	case levelCampaign:
		return h.campaign
	}
	return ""
}

// spendRefKey compares ids as the ledger's match does (LedgerCost::tieKey()).
func spendRefKey(ref string) string { return strings.ToLower(strings.TrimRight(ref, " ")) }

type spendCell struct {
	day, ref      string
	billed, held  int64
	lines         []int
	isBilled      bool
	isHeld        bool
	billCurrency  string
	heldCurrency  string
	campaign      string
	mixedCurrency bool
}

// spendBook is the platform's bill beside the install's spend, by id and day.
type spendBook struct {
	level    string
	cells    map[string]*spendCell
	campaign map[string]string // ad key -> the campaign the ledger has it in
}

func (b *spendBook) key(ref, day string) string { return spendRefKey(ref) + "\x00" + day }

// buildSpendBook adds both sides up. Held spend outside [from, to] days, or of an ad account the
// bill says nothing about, is left out: the bill is not expected to have it.
func buildSpendBook(level string, bill []billLine, held []heldSpend) *spendBook {
	b := &spendBook{level: level, cells: map[string]*spendCell{}, campaign: map[string]string{}}
	cell := func(ref, day string) *spendCell {
		k := b.key(ref, day)
		if b.cells[k] == nil {
			b.cells[k] = &spendCell{day: day, ref: ref}
		}
		return b.cells[k]
	}
	first, last := "", ""
	billedRefs := map[string]bool{}
	for _, l := range bill {
		if l.bad != "" {
			continue
		}
		if first == "" || l.day < first {
			first = l.day
		}
		if l.day > last {
			last = l.day
		}
		billedRefs[spendRefKey(l.ref)] = true
		c := cell(l.ref, l.day)
		c.mixedCurrency = c.mixedCurrency || (c.isBilled && c.billCurrency != l.currency)
		c.isBilled, c.billCurrency = true, l.currency
		c.billed += l.units
		c.lines = append(c.lines, l.line)
	}
	accounts := map[string]bool{}
	for _, h := range held {
		if billedRefs[spendRefKey(h.ref(level))] {
			accounts[h.platform+"\x00"+h.account] = true
		}
	}
	for _, h := range held {
		if h.ad != "" && h.campaign != "" {
			b.campaign[spendRefKey(h.ad)] = h.campaign
		}
		if h.day < first || h.day > last || !accounts[h.platform+"\x00"+h.account] {
			continue
		}
		c := cell(h.ref(level), h.day)
		c.mixedCurrency = c.mixedCurrency || (c.isHeld && c.heldCurrency != h.currency)
		c.isHeld, c.heldCurrency = true, h.currency
		c.held += h.units
		if h.campaign != "" {
			c.campaign = h.campaign
		}
	}
	return b
}

// cite names the bill's lines and the install's spend a click's cost is in: its ad (or the ad's
// campaign, or the day) on the day it arrived.
func (b *spendBook) cite(f *reconcileFinding, day string) {
	// A day's total is of every click, or of one account's: no click's row says it is among them.
	if b == nil || day == "" || b.level == levelDay {
		return
	}
	ref := ""
	switch b.level {
	case levelAd:
		ref = f.AdID
	case levelCampaign:
		ref = b.campaign[spendRefKey(f.AdID)]
	}
	if ref == "" {
		return
	}
	c := b.cells[b.key(ref, day)]
	if c == nil {
		return
	}
	f.Lines, f.Day = c.lines, day
	if b.level == levelCampaign {
		f.PlatformRef = ref
	}
	if c.isHeld {
		f.RecordedSpend = unitsPtr(c.held)
	}
}

// judge compares every cell. An id whose days differ and whose total agrees is a day boundary, not
// a dispute: platforms count days in the ad account's own zone.
func (b *spendBook) judge(tolerance int64) []reconcileFinding {
	keys := make([]string, 0, len(b.cells))
	billed, held := map[string]int64{}, map[string]int64{}
	days := map[string]int{}
	for k, c := range b.cells {
		keys = append(keys, k)
		id := spendRefKey(c.ref)
		billed[id] += c.billed
		held[id] += c.held
		days[id]++
	}
	sort.Strings(keys)
	out := make([]reconcileFinding, 0, len(keys))
	for _, k := range keys {
		c := b.cells[k]
		id := spendRefKey(c.ref)
		f := reconcileFinding{Side: "spend", Currency: c.heldCurrency, Ours: unitsPtr(c.held), Theirs: unitsPtr(c.billed),
			spendRef: spendRef{Lines: c.lines, Day: c.day}}
		if b.level == levelAd {
			f.AdID = c.ref
			f.PlatformRef = c.campaign
		} else {
			f.PlatformRef = c.ref
		}
		f.RecordedSpend = nil
		if f.Currency == "" {
			f.Currency = c.billCurrency
		} else if c.billCurrency != "" && c.billCurrency != f.Currency {
			f.TheirCurrency = c.billCurrency
		}
		what := "that day"
		if c.ref != "" {
			what = fmt.Sprintf("%s %s", b.level, c.ref)
		}
		say := func(rule, format string, args ...interface{}) {
			f.Rule = rule
			f.Explanation = fmt.Sprintf(format, args...)
			_, f.Settle, _ = reconcileRuleInfo(rule)
		}
		theirs, ours := formatImportUnits(c.billed), formatImportUnits(c.held)
		switch {
		case c.mixedCurrency:
			f.Ours, f.Theirs = nil, nil
			say(ruleSpendCurrency, "One side holds more than one currency for %s on %s, so nothing was compared.", what, c.day)
		case f.TheirCurrency != "":
			say(ruleSpendCurrency, "The platform billed %s %s for %s on %s and Prosper202 holds %s %s, so the amounts were not compared.",
				theirs, c.billCurrency, what, c.day, ours, c.heldCurrency)
		case absUnits(c.held-c.billed) <= tolerance:
			say(ruleSpendMatched, "%s for %s on %s on both sides.", theirs, what, c.day)
		case days[id] > 1 && absUnits(held[id]-billed[id]) <= tolerance*int64(days[id]):
			say(ruleSpendDayShift, "Billed %s and held %s for %s on %s; over the window the two agree at %s.", theirs, ours, what, c.day, formatImportUnits(billed[id]))
		case !c.isHeld:
			say(ruleSpendNotRecorded, "The platform billed %s for %s on %s and Prosper202 holds none.", theirs, what, c.day)
		case !c.isBilled:
			say(ruleSpendNotBilled, "Prosper202 holds %s for %s on %s and the file has no line for it.", ours, what, c.day)
		default:
			say(ruleSpendDiffers, "The platform billed %s for %s on %s; Prosper202 holds %s.", theirs, what, c.day, ours)
		}
		out = append(out, f)
	}
	return out
}

// sortFindings lists what is to be settled first, by rule, the largest difference first in each.
func sortFindings(fs []reconcileFinding) {
	size := func(f *reconcileFinding) int64 {
		if d := f.difference(); d != nil {
			return absUnits(*d)
		}
		return math.MaxInt64
	}
	sort.SliceStable(fs, func(i, j int) bool {
		a, b := &fs[i], &fs[j]
		oa, _, _ := reconcileRuleInfo(a.Rule)
		ob, _, _ := reconcileRuleInfo(b.Rule)
		if oa != ob {
			return oa < ob
		}
		if sa, sb := size(a), size(b); sa != sb {
			return sa > sb
		}
		return a.ConvID < b.ConvID
	})
}
