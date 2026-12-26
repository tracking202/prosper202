package cmd

import (
	"bytes"
	"encoding/csv"
	"errors"
	"fmt"
	"html/template"
	"io/fs"
	"os"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"time"
)

// The packet of `p202 reconcile`: a page for each counterparty with the differences it can settle,
// and a CSV of every finding with the rows it came from.

const (
	packetNetwork  = "network.html"
	packetPlatform = "platform.html"
	packetFindings = "findings.csv"
)

// packetIsFree refuses a directory that already holds a packet: one may have been sent.
func packetIsFree(dir string) error {
	if info, err := os.Stat(dir); err == nil && !info.IsDir() {
		return validationError("--packet %s is a file", dir).WithHint("Name a directory; it is made when it does not exist.")
	} else if err != nil && !errors.Is(err, fs.ErrNotExist) {
		return validationError("cannot read --packet %s: %v", dir, err).WithHint("Name a directory you can write to.")
	}
	for _, name := range []string{packetNetwork, packetPlatform, packetFindings} {
		if _, err := os.Lstat(filepath.Join(dir, name)); err == nil {
			return validationError("%s already holds a packet (%s)", dir, name).
				WithHint("Name another directory, or move the old packet away.")
		}
	}
	return nil
}

func writePacket(dir string, rep *reconcileReport, preparedBy string) ([]string, error) {
	pages := map[string][]byte{}
	var err error
	if rep.Payouts != nil {
		if pages[packetNetwork], err = networkPage(rep, preparedBy); err != nil {
			return nil, err
		}
	}
	if rep.Spend != nil {
		if pages[packetPlatform], err = platformPage(rep, preparedBy); err != nil {
			return nil, err
		}
	}
	if pages[packetFindings], err = findingsCSV(rep); err != nil {
		return nil, err
	}
	hint := "Name a directory you can write to with --packet."
	if err := os.MkdirAll(dir, 0o700); err != nil {
		return nil, validationError("cannot make --packet %s: %v", dir, err).WithHint("%s", hint)
	}
	var written []string
	for _, name := range []string{packetNetwork, packetPlatform, packetFindings} {
		if pages[name] == nil {
			continue
		}
		path := filepath.Join(dir, name)
		if err := writeNewPrivateFile(path, pages[name]); err != nil {
			for _, w := range written {
				_ = os.Remove(w)
			}
			return nil, validationError("cannot write %s: %v", path, err).WithHint("%s", hint)
		}
		written = append(written, path)
	}
	return written, nil
}

func writeNewPrivateFile(path string, data []byte) error {
	f, err := os.OpenFile(path, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o600)
	if err != nil {
		return err
	}
	if _, err := f.Write(data); err != nil {
		return errors.Join(err, f.Close(), os.Remove(path))
	}
	if err := f.Close(); err != nil {
		return errors.Join(err, os.Remove(path))
	}
	return nil
}

var findingsColumns = []string{"rule", "settle_with", "explanation", "ours", "theirs", "difference", "currency", "their_currency",
	"payouts_file", "payout_lines", "subid", "transaction_id", "their_time",
	"conv_id", "click_id", "conv_time", "campaign_id", "campaign",
	"spend_file", "spend_lines", "spend_day", "ad_id", "platform_campaign_id", "recorded_spend"}

var csvPlainNumber = regexp.MustCompile(`^-?\d+(\.\d+)?$`)

// csvCell keeps a spreadsheet from running a cell that came from a file or a visitor as a formula.
func csvCell(v string) string {
	if v != "" && strings.ContainsRune("=+-@\t\r", rune(v[0])) && !csvPlainNumber.MatchString(v) {
		return "'" + v
	}
	return v
}

func findingsCSV(rep *reconcileReport) ([]byte, error) {
	var buf bytes.Buffer
	w := csv.NewWriter(&buf)
	if err := w.Write(findingsColumns); err != nil {
		return nil, fmt.Errorf("writing %s: %w", packetFindings, err)
	}
	stamp := func(at int64) string {
		if at <= 0 {
			return ""
		}
		return time.Unix(at, 0).UTC().Format(time.RFC3339)
	}
	id := func(n int64) string {
		if n <= 0 {
			return ""
		}
		return strconv.FormatInt(n, 10)
	}
	money := func(n *int64) string {
		if n == nil {
			return ""
		}
		return formatImportUnits(*n)
	}
	lines := func(ns []int) string { return strings.ReplaceAll(joinInts(ns), " and ", ", ") }
	for i := range rep.Findings {
		f := &rep.Findings[i]
		payoutsFile, spendFile := "", ""
		if len(f.PayoutLines) > 0 {
			payoutsFile = filepath.Base(rep.Payouts.File)
		}
		if len(f.Lines) > 0 {
			spendFile = filepath.Base(rep.Spend.File)
		}
		row := []string{f.Rule, f.Settle, f.Explanation, money(f.Ours), money(f.Theirs), money(f.difference()), f.Currency, f.TheirCurrency,
			payoutsFile, lines(f.PayoutLines), f.Subid, f.TransactionID, stamp(f.TheirTime),
			id(f.ConvID), id(f.ClickID), stamp(f.ConvTime), id(f.CampaignID), f.Campaign,
			spendFile, lines(f.Lines), f.Day, f.AdID, f.PlatformRef, money(f.RecordedSpend)}
		for j := range row {
			row[j] = csvCell(row[j])
		}
		if err := w.Write(row); err != nil {
			return nil, fmt.Errorf("writing %s: %w", packetFindings, err)
		}
	}
	w.Flush()
	if err := w.Error(); err != nil {
		return nil, fmt.Errorf("writing %s: %w", packetFindings, err)
	}
	return buf.Bytes(), nil
}

// packetPage is one counterparty's page. It names our records and theirs, never the other
// counterparty's: a network does not learn what its sales cost.
type packetPage struct {
	Title, To, From, File, Window, Made string
	Asks                                []packetAsk
	Others                              []ruleTotal
	Heads                               []string
}

type packetAsk struct {
	Title, Ask string
	Totals     []string
	Rows       [][]string
}

var packetAsks = map[string][2]string{
	ruleNotPaid:         {"Sales missing from your report", "Please add these sales, or tell us why they were not credited."},
	ruleAmountDiffers:   {"Sales at another amount", "Please correct the amounts, or send us the terms they were worked out by."},
	ruleReversedByThem:  {"Sales you reversed or refused", "Please send us the reason for each reversal."},
	ruleDuplicateInFile: {"Sales listed more than once", "Please tell us which line stands."},
	ruleClickUnknown:    {"Sales on a click we do not have", "Please check the SubID you received for these."},
	ruleClickDiffers:    {"Sales on another click", "Please check the SubID you hold for these transactions."},
	ruleCurrencyDiffers: {"Sales in another currency", "Please confirm the currency and the rate."},
	ruleSpendDiffers:    {"Days billed at another amount", "Please confirm the final billed amount for each day."},
	ruleSpendNotBilled:  {"Days missing from your report", "Please confirm whether these days were billed."},
	ruleSpendCurrency:   {"Days in another currency", "Please confirm the currency the account is billed in."},
}

func (rep *reconcileReport) page(side, settle string, row func(*reconcileFinding) []string) (asks []packetAsk, others []ruleTotal) {
	byRule := map[string]*packetAsk{}
	var order []string
	for i := range rep.Findings {
		f := &rep.Findings[i]
		if f.Side != side || f.Settle != settle {
			continue
		}
		if byRule[f.Rule] == nil {
			words := packetAsks[f.Rule]
			byRule[f.Rule] = &packetAsk{Title: words[0], Ask: words[1]}
			order = append(order, f.Rule)
		}
		byRule[f.Rule].Rows = append(byRule[f.Rule].Rows, row(f))
	}
	for _, t := range rep.totals(side) {
		if t.Settle != settle {
			others = append(others, t)
			continue
		}
		a := byRule[t.Rule]
		a.Totals = append(a.Totals, fmt.Sprintf("%s: ours %s, yours %s, difference %s", t.Currency,
			formatImportUnits(t.Ours), formatImportUnits(t.Theirs), formatImportUnits(t.Difference)))
	}
	for _, r := range order {
		asks = append(asks, *byRule[r])
	}
	return asks, others
}

func pageMoney(n *int64, currency string) string {
	if n == nil {
		return "—"
	}
	return strings.TrimSpace(formatImportUnits(*n) + " " + currency)
}

func networkPage(rep *reconcileReport, preparedBy string) ([]byte, error) {
	stamp := func(at int64) string {
		if at <= 0 {
			return "—"
		}
		return time.Unix(at, 0).In(rep.Zone).Format("2006-01-02 15:04")
	}
	dash := func(v string) string {
		if v == "" {
			return "—"
		}
		return v
	}
	asks, others := rep.page("payouts", "network", func(f *reconcileFinding) []string {
		theirCurrency := f.Currency
		if f.TheirCurrency != "" {
			theirCurrency = f.TheirCurrency
		}
		sub := f.Subid
		if sub == "" && f.ClickID > 0 {
			sub = strconv.FormatInt(f.ClickID, 10)
		}
		conv := "—"
		if f.ConvID > 0 {
			conv = strconv.FormatInt(f.ConvID, 10)
		}
		return []string{dash(joinInts(f.PayoutLines)), dash(f.TransactionID), dash(sub), dash(f.Campaign), conv, stamp(f.ConvTime),
			pageMoney(f.Ours, f.Currency), pageMoney(f.Theirs, theirCurrency), pageMoney(f.difference(), f.Currency)}
	})
	name := rep.Payouts.Name
	return renderPacketPage(packetPage{Title: "Payout differences", To: name, From: preparedBy, File: filepath.Base(rep.Payouts.File),
		Window: stamp(rep.From) + " to " + stamp(rep.To) + " (" + rep.Zone.String() + ")", Asks: asks, Others: others,
		Heads: []string{"Your line", "Transaction", "SubID", "Offer", "Our record", "Recorded", "Our amount", "Your amount", "Difference"}})
}

func platformPage(rep *reconcileReport, preparedBy string) ([]byte, error) {
	id := map[string]string{levelAd: "Ad", levelCampaign: "Campaign", levelDay: "Account"}[rep.Spend.Level]
	asks, others := rep.page("spend", "platform", func(f *reconcileFinding) []string {
		theirCurrency := f.Currency
		if f.TheirCurrency != "" {
			theirCurrency = f.TheirCurrency
		}
		ref := f.AdID
		if rep.Spend.Level != levelAd {
			ref = f.PlatformRef
		}
		if ref == "" {
			ref = "all"
		}
		lines := joinInts(f.Lines)
		if lines == "" {
			lines = "—"
		}
		return []string{lines, f.Day, ref, pageMoney(f.Ours, f.Currency), pageMoney(f.Theirs, theirCurrency), pageMoney(f.difference(), f.Currency)}
	})
	return renderPacketPage(packetPage{Title: "Billing differences", To: rep.Spend.Name, From: preparedBy, File: filepath.Base(rep.Spend.File),
		Window: rep.Spend.From + " to " + rep.Spend.To + " (" + rep.Account.Timezone + ")", Asks: asks, Others: others,
		Heads: []string{"Your line", "Day", id, "Our figure", "Your figure", "Difference"}})
}

func renderPacketPage(p packetPage) ([]byte, error) {
	p.Made = time.Now().UTC().Format("2006-01-02")
	var buf bytes.Buffer
	if err := packetTemplate.Execute(&buf, p); err != nil {
		return nil, fmt.Errorf("writing the packet's page: %w", err)
	}
	return buf.Bytes(), nil
}

var packetTemplate = template.Must(template.New("packet").Parse(`<!doctype html>
<html lang="en">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{.Title}}{{with .To}}: {{.}}{{end}}</title>
<style>
body{font:15px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif;color:#1b1f24;background:#fff;margin:2rem auto;max-width:72rem;padding:0 1rem}
h1{font-size:1.5rem;margin:0 0 .25rem}h2{font-size:1.1rem;margin:2rem 0 .25rem}
dl{display:grid;grid-template-columns:max-content 1fr;gap:.15rem 1rem;margin:1rem 0}dt{color:#57606a}dd{margin:0}
.scroll{overflow-x:auto}table{border-collapse:collapse;width:100%;font-size:.875rem;margin:.5rem 0}
th,td{text-align:left;padding:.35rem .6rem;border-bottom:1px solid #d8dee4;vertical-align:top}th{color:#57606a;font-weight:600;white-space:nowrap}
.num{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}.total{color:#57606a;margin:.25rem 0}
@media print{body{margin:0;max-width:none}h2{break-after:avoid}tr{break-inside:avoid}}
</style>
<h1>{{.Title}}</h1>
<dl>
{{with .To}}<dt>For</dt><dd>{{.}}</dd>
{{end}}{{with .From}}<dt>From</dt><dd>{{.}}</dd>
{{end}}<dt>Your report</dt><dd>{{.File}}</dd>
<dt>Period</dt><dd>{{.Window}}</dd>
<dt>Prepared</dt><dd>{{.Made}}</dd>
</dl>
<p>We compared your report with our own tracking records, line by line. The rows below are where the two differ.
“Your line” is the line of your report. Our records show what we recorded; they do not decide what is owed.</p>
{{$heads := .Heads}}{{range .Asks}}
<h2>{{.Title}} ({{len .Rows}})</h2>
<p>{{.Ask}}</p>
{{range .Totals}}<p class="total">{{.}}</p>
{{end}}<div class="scroll"><table>
<thead><tr>{{range $heads}}<th>{{.}}</th>{{end}}</tr></thead>
<tbody>
{{range .Rows}}<tr>{{range .}}<td>{{.}}</td>{{end}}</tr>
{{end}}</tbody>
</table></div>
{{else}}
<p><strong>No differences to settle.</strong></p>
{{end}}{{with .Others}}
<h2>The rest of the comparison</h2>
<div class="scroll"><table>
<thead><tr><th>Result</th><th>Rows</th><th>Currency</th><th>Ours</th><th>Yours</th></tr></thead>
<tbody>
{{range .}}<tr><td>{{.Outward}}</td><td>{{.Count}}</td><td>{{.Currency}}</td><td class="num">{{.OursText}}</td><td class="num">{{.TheirsText}}</td></tr>
{{end}}</tbody>
</table></div>
{{end}}</html>
`))

// outwardWords say a rule's result to the counterparty, whose "you" is not ours.
var outwardWords = map[string]string{
	ruleNotRecorded:      "In your report and not in our records",
	ruleNotCounted:       "In your report, recorded by us and not counted",
	ruleDeletedHere:      "In your report, deleted from our records",
	ruleReversedHere:     "In your report, reversed in our records",
	ruleUnreadable:       "Lines we could not read",
	ruleSpendUnreadable:  "Lines we could not read",
	ruleSpendNotRecorded: "Billed by you and not in our records",
	ruleMatched:          "The same on both sides",
	ruleSpendMatched:     "The same on both sides",
	rulePending:          "Pending in your report",
	ruleNothingOwed:      "Counted by neither side",
	ruleWindowEdge:       "Recorded at the edge of the period, expected in your next report",
	ruleSpendDayShift:    "The days differ and the totals agree",
}

func (t ruleTotal) Outward() string    { return outwardWords[t.Rule] }
func (t ruleTotal) OursText() string   { return formatImportUnits(t.Ours) }
func (t ruleTotal) TheirsText() string { return formatImportUnits(t.Theirs) }
