package cmd

import (
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/spf13/cobra"

	"p202/internal/api"
	"p202/internal/output"
)

// `p202 reconcile`: a network's payouts and an ad platform's bill beside what the install recorded.
// It reads two files and the API, and writes nothing but the packet --packet names.

const (
	// reconcileMargin is read on the early side of the window, so a sale the two clocks put on
	// either side of midnight is still found.
	reconcileMargin = int64(2 * 24 * 3600)

	// reconcileMaxClickReads bounds the clicks read one by one for lines nothing in the window
	// matched; past it the file or the window is the wrong one.
	reconcileMaxClickReads = 2000

	reconcilePage = 500
)

var (
	reconcileSubidRole    = importRole{"payout_subid", "subid-column", "subid", importSubidRole.candidates}
	reconcileCurrencyRole = importRole{"currency", "currency-column", "currency", []string{"currency", "currency_code", "payout_currency"}}
	reconcileStatusRole   = importRole{"status", "status-column", "status", []string{"status", "state", "conversion_status", "order_status", "action_status", "commission_status"}}
	reconcilePayoutRoles  = []importRole{reconcileSubidRole, importPayoutRole, importTxidRole, importTimeRole, reconcileCurrencyRole, reconcileStatusRole}

	spendAdRole       = importRole{"ad", "spend-ad-column", "ad id", []string{"ad_id", "adid", "ad_ref"}}
	spendCampaignRole = importRole{"campaign", "spend-campaign-column", "campaign id", []string{"campaign_id", "campaignid", "campaign_ref"}}
	spendDateRole     = importRole{"day", "spend-date-column", "day", []string{"day", "date", "reporting_starts", "report_date"}}
	spendAmountRole   = importRole{"spend", "spend-column", "spend", []string{"spend", "cost", "amount_spent", "amount_spent_usd",
		"amount_spent_eur", "amount_spent_gbp", "amount_spent_cad", "amount_spent_aud", "billed", "total_spend"}}
	spendCurrencyRole = importRole{"currency", "spend-currency-column", "currency", []string{"currency", "currency_code", "account_currency"}}
	spendRoles        = []importRole{spendAdRole, spendCampaignRole, spendDateRole, spendAmountRole, spendCurrencyRole}
)

// reconcileColumns are the table's; --json, --csv and --fields have the rest.
var reconcileColumns = []string{"rule", "settle_with", "payout_lines", "spend_lines", "conv_id", "click_id", "transaction_id",
	"ours", "theirs", "difference", "currency", "explanation"}

var reconcileCurrencyPattern = regexp.MustCompile(`^[A-Z]{3}$`)

// reconcileRoundedID is an id a spreadsheet rewrote: 120210000000000000 saved as 1.2021E+17.
var reconcileRoundedID = regexp.MustCompile(`^\d(\.\d+)?[eE]\+?\d+$`)

// fileCells reads a row's cells by role.
type fileCells struct {
	rec  importRecord
	cols importColumns
}

func (f fileCells) get(role importRole) (value, bad string, has bool) {
	i := f.cols[role.key].index
	if i < 0 {
		return "", "", false
	}
	if i >= len(f.rec.cells) {
		return "", "", true
	}
	return strings.TrimSpace(f.rec.cells[i].value), f.rec.cells[i].bad, true
}

func reconcileFile(cmd *cobra.Command, flag, path string, roles []importRole) (*importTable, importColumns, error) {
	t, err := readConversionImportFile(path)
	if err != nil {
		return nil, nil, withHint(err, "--%s takes a CSV file with a header row, or a JSON array of objects, as the %s exports it.", flag,
			map[string]string{"payouts": "network", "spend": "ad platform"}[flag])
	}
	cols, used := importColumns{}, map[int]string{}
	for _, role := range roles {
		override, _ := cmd.Flags().GetString(role.flag)
		ch, err := chooseImportColumn(t.headers, role, strings.TrimSpace(override))
		if err != nil {
			return nil, nil, fmt.Errorf("%s: %w", path, err)
		}
		if ch.index >= 0 {
			if other, ok := used[ch.index]; ok {
				return nil, nil, validationError("%s: column %q was chosen as both the %s and the %s", path, ch.header, other, role.label).
					WithHint("Name a different column with --%s <header>.", role.flag)
			}
			used[ch.index] = role.label
		}
		cols[role.key] = ch
	}
	return t, cols, nil
}

func missingColumn(path string, t *importTable, what string, roles ...importRole) error {
	flags := make([]string, len(roles))
	for i, r := range roles {
		flags[i] = "--" + r.flag + " <header>"
	}
	return validationError("%s: no %s column found; the file's headers are: %s", path, what, quoteImportHeaders(t.headers)).
		WithHint("Name it with %s.", strings.Join(flags, " or "))
}

// readPayoutLines reads the network's file. A line that cannot be read is kept with why; a status
// word this does not know refuses the file, since either reading of it would be a guess.
func readPayoutLines(path string, t *importTable, cols importColumns, layout string, loc *time.Location, referrer string, words map[string]string) ([]payoutLine, error) {
	lines := make([]payoutLine, 0, len(t.records))
	unknown := map[string]int{}
	// A status column that is empty all the way down says nothing; one empty cell in it is a line
	// whose status is not known.
	states := false
	for _, rec := range t.records {
		word, _, _ := fileCells{rec, cols}.get(reconcileStatusRole)
		states = states || word != ""
	}
	for _, rec := range t.records {
		cells := fileCells{rec, cols}
		l := payoutLine{line: rec.row, state: statePaid}
		var bad []string

		sub, why, _ := cells.get(reconcileSubidRole)
		l.subid = sub
		if why != "" {
			bad = append(bad, "the subid is "+why)
		} else if sub != "" {
			l.clickID, l.subidWhy = parseImportSubid(sub, referrer)
		}
		tx, why, _ := cells.get(importTxidRole)
		if why != "" {
			bad = append(bad, "the transaction id is "+why)
		}
		l.txid = tx
		if l.subid == "" && l.txid == "" && len(bad) == 0 {
			bad = append(bad, "it has neither a subid nor a transaction id")
		}
		amount, why, _ := cells.get(importPayoutRole)
		if units, _, ok := parseImportAmount(amount); why == "" && ok {
			l.units = units
		} else {
			bad = append(bad, fmt.Sprintf("the payout %q is not a number", amount))
		}
		if at, why, has := cells.get(importTimeRole); has {
			if why == "" && at != "" {
				l.at, why = parseImportTime(at, layout, loc)
			} else if why == "" {
				why = "it has no time"
			}
			if why != "" {
				bad = append(bad, why)
			}
		}
		if cur, why, has := cells.get(reconcileCurrencyRole); has {
			l.currency = strings.ToUpper(cur)
			if why != "" || (cur != "" && !reconcileCurrencyPattern.MatchString(l.currency)) {
				bad = append(bad, fmt.Sprintf("the currency %q is not a three-letter code", cur))
			}
		}
		if word, _, has := cells.get(reconcileStatusRole); has && word != "" {
			state, ok := words[normalizeImportHeader(word)]
			if !ok {
				state, ok = payoutStates[normalizeImportHeader(word)]
			}
			if !ok {
				unknown[word]++
			}
			l.state = state
		} else if states {
			bad = append(bad, "it has no status")
		}
		l.bad = strings.Join(bad, "; ")
		lines = append(lines, l)
	}
	if len(unknown) > 0 {
		names := make([]string, 0, len(unknown))
		for w := range unknown {
			names = append(names, strconv.Quote(w))
		}
		sort.Strings(names)
		return nil, validationError("%s: the status column %q has %s this command does not know: %s", path, cols[reconcileStatusRole.key].header,
			map[bool]string{true: "a word", false: "words"}[len(names) == 1], strings.Join(names, ", ")).
			WithHint("Say what each means with --status-as '<word>=paid', '<word>=pending' or '<word>=unpaid' (repeat the flag).")
	}
	for _, l := range lines {
		if l.bad == "" {
			return lines, nil
		}
	}
	return nil, validationError("%s: no line could be read (line %d: %s)", path, lines[0].line, lines[0].bad).
		WithHint("Name the right columns (--subid-column, --payout-column, --txid-column, --time-column), or the date's layout with --time-format, e.g. '01/02/2006 15:04'.")
}

func statusWords(cmd *cobra.Command) (map[string]string, error) {
	given, _ := cmd.Flags().GetStringArray("status-as")
	out := map[string]string{}
	for _, g := range given {
		word, state, ok := strings.Cut(g, "=")
		word, state = normalizeImportHeader(word), strings.ToLower(strings.TrimSpace(state))
		if !ok || word == "" || (state != statePaid && state != statePending && state != stateUnpaid) {
			return nil, validationError("--status-as %q is not <word>=paid, <word>=pending or <word>=unpaid", g).
				WithHint("One word of the file's status column each time, e.g. --status-as 'scrubbed=unpaid'.")
		}
		if other, dup := out[word]; dup && other != state {
			return nil, validationError("--status-as gives %q two meanings: %s and %s", word, other, state).
				WithHint("Keep one.")
		}
		out[word] = state
	}
	return out, nil
}

func readBillLines(path string, t *importTable, cols importColumns, layout string, loc *time.Location) (string, []billLine, error) {
	level, ref := levelDay, importRole{}
	switch {
	case cols[spendAdRole.key].index >= 0:
		level, ref = levelAd, spendAdRole
	case cols[spendCampaignRole.key].index >= 0:
		level, ref = levelCampaign, spendCampaignRole
	}
	lines := make([]billLine, 0, len(t.records))
	readable := false
	for _, rec := range t.records {
		cells := fileCells{rec, cols}
		l := billLine{line: rec.row}
		var bad []string
		if level != levelDay {
			v, why, _ := cells.get(ref)
			switch {
			case why != "" || v == "":
				bad = append(bad, "it has no "+ref.label)
			case reconcileRoundedID.MatchString(v):
				bad = append(bad, fmt.Sprintf("the %s %q was rounded by a spreadsheet; use the platform's own export", ref.label, v))
			}
			l.ref = v
		}
		day, why, _ := cells.get(spendDateRole)
		at := int64(0)
		if why == "" && day != "" {
			at, why = parseImportTime(day, layout, loc)
		} else if why == "" {
			why = "it has no day"
		}
		if why != "" {
			bad = append(bad, strings.ReplaceAll(why, "--time-format", "--spend-date-format"))
		} else {
			l.day = time.Unix(at, 0).In(loc).Format("2006-01-02")
		}
		amount, why, _ := cells.get(spendAmountRole)
		if units, _, ok := parseImportAmount(amount); why == "" && ok {
			l.units = units
		} else {
			bad = append(bad, fmt.Sprintf("the spend %q is not a number", amount))
		}
		if cur, why, has := cells.get(spendCurrencyRole); has {
			l.currency = strings.ToUpper(cur)
			if why != "" || (cur != "" && !reconcileCurrencyPattern.MatchString(l.currency)) {
				bad = append(bad, fmt.Sprintf("the currency %q is not a three-letter code", cur))
			}
		}
		l.bad = strings.Join(bad, "; ")
		readable = readable || l.bad == ""
		lines = append(lines, l)
	}
	if !readable {
		return "", nil, validationError("%s: no line could be read (line %d: %s)", path, lines[0].line, lines[0].bad).
			WithHint("Name the right columns (--spend-ad-column, --spend-campaign-column, --spend-date-column, --spend-column), or the day's layout with --spend-date-format, e.g. '01/02/2006'.")
	}
	return level, lines, nil
}

// ─── What the install answers ──────────────────────────────────────────

type reconcileAccount struct {
	Timezone string `json:"timezone"`
	Currency string `json:"currency"`
}

func fetchReconcileAccount(c *api.Client) (reconcileAccount, error) {
	data, err := c.Get("me", nil)
	if err != nil {
		return reconcileAccount{}, withStatusHint(err, statusHint{http.StatusNotFound, "", reconcileOldServer})
	}
	var resp struct {
		Data struct {
			Account reconcileAccount `json:"account"`
		} `json:"data"`
	}
	if err := json.Unmarshal(data, &resp); err != nil {
		return reconcileAccount{}, fmt.Errorf("reading the account's time zone: %w", err)
	}
	if resp.Data.Account.Timezone == "" || resp.Data.Account.Currency == "" {
		return reconcileAccount{}, &CLIError{Category: "server", ExitCode: ExitServer,
			Message: "the server did not say the account's time zone and currency", Hint: reconcileOldServer}
	}
	return resp.Data.Account, nil
}

const reconcileOldServer = "The server needs Prosper202 1.9.84 or later for `p202 reconcile`; `p202 system version` shows what it runs."

// installConversion is a row of GET /conversions.
type installConversion struct {
	ConvID           int64        `json:"conv_id"`
	ClickID          int64        `json:"click_id"`
	TransactionID    *string      `json:"transaction_id"`
	CampaignID       int64        `json:"campaign_id"`
	Campaign         *string      `json:"aff_campaign_name"`
	CategoryID       *int64       `json:"aff_network_id"`
	Payout           *json.Number `json:"click_payout"`
	ClickTime        int64        `json:"click_time"`
	ConvTime         int64        `json:"conv_time"`
	Source           string       `json:"source"`
	Payable          bool         `json:"payable"`
	ReversesConvID   *int64       `json:"reverses_conv_id"`
	SupersededBy     *int64       `json:"superseded_by"`
	SupersededReason *string      `json:"superseded_reason"`
	Currency         *string      `json:"currency"`
	StatedAmount     *json.Number `json:"stated_amount"`
	StatedCurrency   *string      `json:"stated_currency"`
	ClickAdID        *string      `json:"click_ad_id"`
}

func textOf(s *string) string {
	if s == nil {
		return ""
	}
	return *s
}

// amountUnits reads an amount the server sent as a JSON number, which may be in exponent form.
func amountUnits(n *json.Number, what string) (int64, error) {
	if n == nil {
		return 0, &CLIError{Category: "auth", ExitCode: ExitAuth, Message: "the server leaves out " + what,
			Hint: "Your role does not see campaign figures: use a key of a user who does (`p202 whoami`)."}
	}
	f, err := n.Float64()
	if err != nil {
		return 0, fmt.Errorf("reading %s %q: %w", what, n.String(), err)
	}
	units, _, ok := parseImportAmount(strconv.FormatFloat(f, 'f', 5, 64))
	if !ok {
		return 0, fmt.Errorf("reading %s: %q is not an amount", what, n.String())
	}
	return units, nil
}

// notCountedReason is why a stored conversion is not in its click's value, "" when it is. A row
// from before the ledger is: its value was carried in.
func notCountedReason(payable bool, reason string, by *int64) string {
	replaced := "a later conversion of the click replaced it"
	if by != nil && *by > 0 {
		replaced = fmt.Sprintf("conversion %d of the click replaced it", *by)
	}
	switch {
	case !payable:
		return "it is recorded as an outcome that is not paid"
	case reason == "" || reason == "pre_ledger":
		return ""
	case reason == "batch":
		return "a revenue upload replaced it"
	case reason == "replace":
		return replaced
	}
	return "it was " + strings.ReplaceAll(reason, "_", " ")
}

// fetchInstallSales reads every conversion since the window's start, less the margin, with no end:
// a reversal comes after the sale it takes back, often long after the window.
func fetchInstallSales(c *api.Client, from int64) ([]*installSale, error) {
	rows := map[int64]installConversion{}
	total := 0
	for offset := 0; ; offset += reconcilePage {
		data, err := c.Get("conversions", map[string]string{"time_from": strconv.FormatInt(from-reconcileMargin, 10),
			"limit": strconv.Itoa(reconcilePage), "offset": strconv.Itoa(offset)})
		if err != nil {
			return nil, fmt.Errorf("reading the install's conversions: %w", err)
		}
		var page struct {
			Data       []json.RawMessage `json:"data"`
			Pagination struct {
				Total int `json:"total"`
			} `json:"pagination"`
		}
		if err := json.Unmarshal(data, &page); err != nil {
			return nil, fmt.Errorf("reading the install's conversions: %w", err)
		}
		for _, raw := range page.Data {
			var fields map[string]json.RawMessage
			var row installConversion
			if err := errors.Join(json.Unmarshal(raw, &fields), json.Unmarshal(raw, &row)); err != nil {
				return nil, fmt.Errorf("reading a conversion of the install: %w", err)
			}
			if _, ok := fields["click_ad_id"]; !ok {
				return nil, &CLIError{Category: "server", ExitCode: ExitServer,
					Message: "the server's conversions do not say which ad and category they belong to", Hint: reconcileOldServer}
			}
			rows[row.ConvID] = row
		}
		total = page.Pagination.Total
		if len(page.Data) < reconcilePage || offset+reconcilePage >= total {
			break
		}
	}
	if len(rows) < total {
		return nil, &CLIError{Category: "server", ExitCode: ExitServer,
			Message: fmt.Sprintf("conversions were removed while they were read (%d of %d arrived)", len(rows), total), Hint: "Run the command again."}
	}
	return installSales(rows)
}

func installSales(rows map[int64]installConversion) ([]*installSale, error) {
	ids := make([]int64, 0, len(rows))
	preLedger := map[int64]bool{}
	for id, r := range rows {
		ids = append(ids, id)
		if textOf(r.SupersededReason) == "pre_ledger" {
			preLedger[r.ClickID] = true
		}
	}
	sort.Slice(ids, func(i, j int) bool { return ids[i] < ids[j] })
	byID, out := map[int64]*installSale{}, []*installSale{}
	for _, id := range ids {
		r := rows[id]
		reason := textOf(r.SupersededReason)
		if r.ReversesConvID != nil || reason == "replay" || reason == "reevaluation" || (r.Source == "legacy_baseline" && preLedger[r.ClickID]) {
			continue
		}
		units, err := amountUnits(r.Payout, "the conversions' amounts")
		if err != nil {
			return nil, err
		}
		s := &installSale{convID: id, clickID: r.ClickID, txid: textOf(r.TransactionID), units: units, currency: textOf(r.Currency),
			statedIn: textOf(r.StatedCurrency), at: r.ConvTime, clickTime: r.ClickTime, ad: textOf(r.ClickAdID),
			campaignID: r.CampaignID, campaign: textOf(r.Campaign), notCounted: notCountedReason(r.Payable, reason, r.SupersededBy),
			undated: r.Source == "legacy_baseline" || r.Source == "revenue_upload" || r.Source == "subid_upload"}
		if r.CategoryID != nil {
			s.category = *r.CategoryID
		}
		if r.StatedAmount != nil {
			stated, err := amountUnits(r.StatedAmount, "the amounts postbacks stated")
			if err != nil {
				return nil, err
			}
			s.stated = &stated
		}
		byID[id] = s
		out = append(out, s)
	}
	for _, id := range ids {
		r := rows[id]
		if r.ReversesConvID == nil {
			continue
		}
		if s := byID[*r.ReversesConvID]; s != nil {
			units, err := amountUnits(r.Payout, "the conversions' amounts")
			if err != nil {
				return nil, err
			}
			s.reversed += units
			s.reversals++
		}
	}
	return out, nil
}

// fetchClickSales reads the clicks of lines nothing in the window matched: every conversion of
// each, deleted ones and those outside the window included, that `have` does not hold yet.
func fetchClickSales(c *api.Client, left []*payoutSale, have []*installSale) ([]*installSale, map[int64]clickFacts, error) {
	known := map[int64]bool{}
	for _, s := range have {
		known[s.convID] = true
	}
	var clicks []int64
	seen := map[int64]bool{}
	for _, t := range left {
		if id := t.first.clickID; id > 0 && !seen[id] {
			seen[id] = true
			clicks = append(clicks, id)
		}
	}
	if len(clicks) > reconcileMaxClickReads {
		return nil, nil, validationError("%d clicks of the file have no conversion in the window, more than the %d this command looks up one by one", len(clicks), reconcileMaxClickReads).
			WithHint("The subid column or the window is probably the wrong one: name them with --subid-column, --time-from and --time-to, or split the file by date.")
	}
	facts := map[int64]clickFacts{}
	var out []*installSale
	for _, id := range clicks {
		data, err := c.Get(fmt.Sprintf("clicks/%d/conversions", id), nil)
		if isClickNotFound(err) {
			facts[id] = clickFacts{missing: true}
			continue
		}
		if err != nil {
			return nil, nil, fmt.Errorf("reading click %d: %w", id, err)
		}
		var ans struct {
			Data []struct {
				ConvID           int64        `json:"conv_id"`
				Amount           *json.Number `json:"amount"`
				Currency         *string      `json:"currency"`
				StatedAmount     *json.Number `json:"stated_amount"`
				StatedCurrency   *string      `json:"stated_currency"`
				Payable          bool         `json:"payable"`
				Deleted          bool         `json:"deleted"`
				SupersededReason *string      `json:"superseded_reason"`
				SupersededBy     *int64       `json:"superseded_by"`
				Source           string       `json:"source"`
				TransactionID    *string      `json:"transaction_id"`
				ReversesConvID   *int64       `json:"reverses_conv_id"`
				ConvTime         int64        `json:"conv_time"`
			} `json:"data"`
			Click struct {
				ClickTime  int64   `json:"click_time"`
				AdID       *string `json:"ad_id"`
				CampaignID int64   `json:"campaign_id"`
				Campaign   *string `json:"campaign_name"`
			} `json:"click"`
		}
		if err := json.Unmarshal(data, &ans); err != nil {
			return nil, nil, fmt.Errorf("reading click %d: %w", id, err)
		}
		facts[id] = clickFacts{at: ans.Click.ClickTime, ad: textOf(ans.Click.AdID)}
		rows, deleted := map[int64]installConversion{}, map[int64]bool{}
		for _, r := range ans.Data {
			if r.Deleted && r.ReversesConvID != nil {
				continue
			}
			rows[r.ConvID] = installConversion{ConvID: r.ConvID, ClickID: id, TransactionID: r.TransactionID, CampaignID: ans.Click.CampaignID,
				Campaign: ans.Click.Campaign, Payout: r.Amount, ClickTime: ans.Click.ClickTime, ConvTime: r.ConvTime, Source: r.Source, Payable: r.Payable,
				ReversesConvID: r.ReversesConvID, SupersededBy: r.SupersededBy, SupersededReason: r.SupersededReason, Currency: r.Currency,
				StatedAmount: r.StatedAmount, StatedCurrency: r.StatedCurrency, ClickAdID: ans.Click.AdID}
			deleted[r.ConvID] = r.Deleted
		}
		sales, err := installSales(rows)
		if err != nil {
			return nil, nil, err
		}
		for _, s := range sales {
			if !known[s.convID] {
				s.deleted = deleted[s.convID]
				out = append(out, s)
			}
		}
	}
	return out, facts, nil
}

// fetchLedgerSpend reads the spend ledger's days. With no platform named, one is taken only when
// the ledger's rows leave no other.
func fetchLedgerSpend(c *api.Client, platform, level, from, to string, bill []billLine) ([]heldSpend, string, error) {
	params := map[string]string{"interval": "day", "time_from": from, "time_to": to, "limit": strconv.Itoa(spendListMaxLimit)}
	if platform != "" {
		params["platform"] = platform
	}
	data, err := c.Get("spend-ledger", params)
	if err != nil {
		return nil, "", withStatusHint(err,
			statusHint{http.StatusForbidden, "", "Reading the spend ledger needs a key with the spend-ledger:read scope."},
			statusHint{http.StatusUnprocessableEntity, "platform", "--platform takes a platform's name as `p202 spend list` shows it, such as openai_ads."})
	}
	var resp struct {
		Data []struct {
			Period   string       `json:"period"`
			Platform string       `json:"platform"`
			Account  string       `json:"account_ref"`
			Campaign *string      `json:"campaign_ref"`
			Ad       string       `json:"ad_ref"`
			Spend    *json.Number `json:"spend"`
			Currency string       `json:"currency"`
		} `json:"data"`
		Truncated bool `json:"truncated"`
	}
	if err := json.Unmarshal(data, &resp); err != nil {
		return nil, "", fmt.Errorf("reading the spend ledger: %w", err)
	}
	if resp.Truncated {
		return nil, "", validationError("the spend ledger has more than %d ad-days from %s to %s", spendListMaxLimit, from, to).
			WithHint("Name one --platform, or split the platform's file into shorter periods and run each.")
	}
	refs := map[string]bool{}
	for _, l := range bill {
		if l.bad == "" {
			refs[spendRefKey(l.ref)] = true
		}
	}
	var held []heldSpend
	platforms, matched := map[string]bool{}, map[string]bool{}
	for _, r := range resp.Data {
		units, err := amountUnits(r.Spend, "the spend ledger's amounts")
		if err != nil {
			return nil, "", err
		}
		h := heldSpend{day: r.Period, platform: r.Platform, account: r.Account, campaign: textOf(r.Campaign), ad: r.Ad, currency: r.Currency, units: units}
		held = append(held, h)
		platforms[h.platform] = true
		if level != levelDay && refs[spendRefKey(h.ref(level))] {
			matched[h.platform] = true
		}
	}
	if len(held) == 0 {
		return nil, "", validationError("the spend ledger holds nothing%s from %s to %s, so there is no figure to compare the bill with",
			map[bool]string{true: "", false: " for platform " + platform}[platform == ""], from, to).
			WithHint("Compare the bill with what your clicks cost instead: --ppc-account-id <id> of the traffic source account it is for (`p202 ppc-account list`).")
	}
	if platform == "" {
		from := platforms
		if len(matched) > 0 {
			from = matched
		}
		names := make([]string, 0, len(from))
		for p := range from {
			names = append(names, p)
		}
		sort.Strings(names)
		if len(names) != 1 {
			return nil, "", validationError("the spend ledger holds more than one platform in this window: %s", strings.Join(names, ", ")).
				WithHint("Say which one the file is from with --platform <name>.")
		}
		platform = names[0]
		only := held[:0]
		for _, h := range held {
			if h.platform == platform {
				only = append(only, h)
			}
		}
		held = only
	}
	return held, platform, nil
}

// fetchClickCosts reads what an account's clicks cost per day, for a platform with no ledger.
func fetchClickCosts(c *api.Client, account, from, to, currency string) ([]heldSpend, error) {
	data, err := c.Get("reports/timeseries", map[string]string{"interval": "day", "ppc_account_id": account, "time_from": from, "time_to": to, "show": "all"})
	if err != nil {
		return nil, fmt.Errorf("reading the clicks' cost per day: %w", err)
	}
	var resp struct {
		Data []struct {
			Period string       `json:"period"`
			Cost   *json.Number `json:"total_cost"`
		} `json:"data"`
		Truncated bool `json:"truncated"`
	}
	if err := json.Unmarshal(data, &resp); err != nil {
		return nil, fmt.Errorf("reading the clicks' cost per day: %w", err)
	}
	if resp.Truncated {
		return nil, validationError("the report has more days than one answer carries").WithHint("Split the platform's file into shorter periods and run each.")
	}
	held := make([]heldSpend, 0, len(resp.Data))
	for _, r := range resp.Data {
		units, err := amountUnits(r.Cost, "the clicks' cost")
		if err != nil {
			return nil, err
		}
		held = append(held, heldSpend{day: r.Period, platform: "clicks", account: account, currency: currency, units: units})
	}
	return held, nil
}

// recordName is the name of one of the account's records, from its own endpoint.
func recordName(c *api.Client, path, id, field, flag, list string) (string, error) {
	data, err := c.Get(path+"/"+id, nil)
	if err != nil {
		return "", withStatusHint(err, statusHint{http.StatusNotFound, "", fmt.Sprintf("--%s names none of yours; `%s` lists them.", flag, list)})
	}
	var resp struct {
		Data map[string]json.RawMessage `json:"data"`
	}
	if err := json.Unmarshal(data, &resp); err != nil {
		return "", fmt.Errorf("reading %s %s: %w", path, id, err)
	}
	var name string
	if err := json.Unmarshal(resp.Data[field], &name); err != nil {
		return "", fmt.Errorf("reading the name of %s %s: %w", path, id, err)
	}
	return name, nil
}

// ─── The command ───────────────────────────────────────────────────────

// reconcileReport is everything one run compared.
type reconcileReport struct {
	Findings []reconcileFinding
	Payouts  *payoutsPart
	Spend    *spendPart
	Account  reconcileAccount
	From, To int64
	Zone     *time.Location
	Notes    []string
}

type payoutsPart struct {
	File     string
	Lines    int
	Columns  map[string]interface{}
	Category int64
	Name     string // the category's name, "" when it is not known
}

type spendPart struct {
	File     string
	Lines    int
	Columns  map[string]interface{}
	Level    string
	Against  string // spend_ledger or click_cost
	Name     string
	From, To string
}

// reconcileWindow reads --time-from and --time-to, or takes the days the file's lines span. The last
// day ends at its last sale when it is today: the file cannot have what comes after its export.
func reconcileWindow(cmd *cobra.Command, lines []payoutLine, loc *time.Location, now time.Time) (from, to int64, err error) {
	bound := func(flag string, end bool) (int64, error) {
		v, _ := cmd.Flags().GetString(flag)
		v = strings.TrimSpace(v)
		if v == "" {
			return 0, nil
		}
		if day, err := time.ParseInLocation("2006-01-02", v, loc); err == nil {
			if end {
				return day.AddDate(0, 0, 1).Unix() - 1, nil
			}
			return day.Unix(), nil
		}
		at, why := parseImportTime(v, "", loc)
		if why != "" || isAllDigits(v) && len(v) != 10 {
			return 0, validationError("--%s %q is not a day (2026-11-01) or a unix second", flag, v).
				WithHint("Pass the first and last day the network's file covers, in --timezone.")
		}
		return at, nil
	}
	if from, err = bound("time-from", false); err != nil {
		return 0, 0, err
	}
	if to, err = bound("time-to", true); err != nil {
		return 0, 0, err
	}
	first, last := int64(0), int64(0)
	for _, l := range lines {
		if l.bad != "" || l.at == 0 {
			continue
		}
		if first == 0 || l.at < first {
			first = l.at
		}
		if l.at > last {
			last = l.at
		}
	}
	if first == 0 && (from == 0 || to == 0) {
		return 0, 0, validationError("the payouts file has no time column, so its period is not known").
			WithHint("Name the column with --time-column <header>, or give the period with --time-from and --time-to.")
	}
	if from == 0 {
		t := time.Unix(first, 0).In(loc)
		from = time.Date(t.Year(), t.Month(), t.Day(), 0, 0, 0, 0, loc).Unix()
	}
	if to == 0 {
		t := time.Unix(last, 0).In(loc)
		to = time.Date(t.Year(), t.Month(), t.Day()+1, 0, 0, 0, 0, loc).Unix() - 1
		if to > now.Unix() {
			to = last
		}
	}
	if from > to {
		return 0, 0, validationError("the window ends before it starts").WithHint("--time-from is the first day of the file's period, --time-to its last.")
	}
	return from, to, nil
}

// clockDrift is how far the file's times are from the install's, in whole half hours, when most
// matched sales agree on it; 0 when they are the same or the file has days only.
func clockDrift(pairs []salePair, loc *time.Location) time.Duration {
	var gaps []int64
	clock := false
	for _, p := range pairs {
		at := p.theirs.first.at
		if at == 0 || p.ours.undated {
			continue
		}
		t := time.Unix(at, 0).In(loc)
		clock = clock || t.Hour() != 0 || t.Minute() != 0 || t.Second() != 0
		gaps = append(gaps, p.ours.at-at)
	}
	if !clock || len(gaps) < 5 {
		return 0
	}
	sort.Slice(gaps, func(i, j int) bool { return gaps[i] < gaps[j] })
	const half = int64(1800)
	mid := gaps[len(gaps)/2]
	steps := (mid + half/2) / half
	if mid < 0 {
		steps = (mid - half/2) / half
	}
	near := 0
	for _, g := range gaps {
		if absUnits(g-steps*half) <= 600 {
			near++
		}
	}
	if steps == 0 || near*2 <= len(gaps) {
		return 0
	}
	return time.Duration(steps*half) * time.Second
}

func columnsMeta(roles []importRole, cols importColumns) map[string]interface{} {
	out := map[string]interface{}{}
	for _, r := range roles {
		key := r.key
		if key == reconcileSubidRole.key {
			key = "subid"
		}
		if ch := cols[r.key]; ch.index >= 0 {
			out[key] = ch.header
		} else {
			out[key] = nil
		}
	}
	return out
}

// reconcileJob is what the flags and the two files say, read before any request.
type reconcileJob struct {
	payouts, spend         string
	payoutTable, billTable *importTable
	payoutCols, billCols   importColumns
	category, ppcAccount   string
	platform               string
	tolerance              int64
	words                  map[string]string
	packet                 string
	preparedBy             string
}

func readReconcileInput(cmd *cobra.Command) (*reconcileJob, error) {
	str := func(name string) string {
		v, _ := cmd.Flags().GetString(name)
		return strings.TrimSpace(v)
	}
	in := &reconcileJob{payouts: str("payouts"), spend: str("spend"), category: str("aff_network_id"), ppcAccount: str("ppc_account_id"),
		platform: str("platform"), packet: str("packet"), preparedBy: str("prepared-by")}
	if in.payouts == "" && in.spend == "" {
		return nil, validationError("reconcile needs a file to compare with: --payouts, --spend or both").
			WithHint("--payouts takes the conversion report your network exports, --spend the daily report your ad platform exports, both as CSV.")
	}
	for flag, needs := range map[string]string{"subid-column": "payouts", "payout-column": "payouts", "txid-column": "payouts", "time-column": "payouts",
		"currency-column": "payouts", "status-column": "payouts", "status-as": "payouts", "time-format": "payouts", "timezone": "payouts",
		"time-from": "payouts", "time-to": "payouts", "aff_network_id": "payouts",
		"spend-ad-column": "spend", "spend-campaign-column": "spend", "spend-date-column": "spend", "spend-column": "spend",
		"spend-currency-column": "spend", "spend-date-format": "spend", "platform": "spend", "ppc_account_id": "spend"} {
		if cmd.Flags().Changed(flag) && str(needs) == "" {
			return nil, validationError("--%s is about the --%s file, and there is none", flag, needs).
				WithHint("Add --%s <file>, or leave --%s out.", needs, flag)
		}
	}
	for flag, id := range map[string]string{"aff_network_id": in.category, "ppc_account_id": in.ppcAccount} {
		if id != "" && !positiveIDPattern.MatchString(id) {
			return nil, validationError("--%s must be a positive integer, got %q", flag, id).
				WithHint("`p202 %s list` shows the ids.", map[string]string{"aff_network_id": "aff-network", "ppc_account_id": "ppc-account"}[flag])
		}
	}
	if in.platform != "" && in.ppcAccount != "" {
		return nil, validationError("--platform reads the spend ledger and --ppc-account-id what the clicks cost: give one").
			WithHint("Use --platform when `p202 spend list` has the platform's rows, --ppc-account-id when it does not.")
	}
	tolerance := str("tolerance")
	units, _, ok := parseImportAmount(tolerance)
	if !ok || units < 0 {
		return nil, validationError("--tolerance %q is not an amount of 0 or more", tolerance).WithHint("It is money, such as 0.01 (the default): differences up to it count as equal.")
	}
	in.tolerance = units
	var err error
	if in.words, err = statusWords(cmd); err != nil {
		return nil, err
	}
	if in.packet != "" {
		if err := packetIsFree(in.packet); err != nil {
			return nil, err
		}
	}
	if in.payouts != "" {
		if in.payoutTable, in.payoutCols, err = reconcileFile(cmd, "payouts", in.payouts, reconcilePayoutRoles); err != nil {
			return nil, err
		}
		if in.payoutCols[importPayoutRole.key].index < 0 {
			return nil, missingColumn(in.payouts, in.payoutTable, "payout", importPayoutRole)
		}
		if in.payoutCols[reconcileSubidRole.key].index < 0 && in.payoutCols[importTxidRole.key].index < 0 {
			return nil, missingColumn(in.payouts, in.payoutTable, "subid or transaction id", reconcileSubidRole, importTxidRole)
		}
	}
	if in.spend != "" {
		if in.billTable, in.billCols, err = reconcileFile(cmd, "spend", in.spend, spendRoles); err != nil {
			return nil, err
		}
		if in.billCols[spendAmountRole.key].index < 0 {
			return nil, missingColumn(in.spend, in.billTable, "spend", spendAmountRole)
		}
		if in.billCols[spendDateRole.key].index < 0 {
			return nil, missingColumn(in.spend, in.billTable, "day", spendDateRole)
		}
	}
	return in, nil
}

func runReconcile(cmd *cobra.Command, _ []string) error {
	if err := rejectMultiProfile(cmd); err != nil {
		return err
	}
	in, err := readReconcileInput(cmd)
	if err != nil {
		return err
	}
	c, err := api.NewFromConfig()
	if err != nil {
		return err
	}
	if err := c.BindTaskReads(); err != nil {
		return err
	}
	rep := &reconcileReport{}
	if rep.Account, err = fetchReconcileAccount(c); err != nil {
		return err
	}
	accountZone, err := time.LoadLocation(rep.Account.Timezone)
	if err != nil {
		return &CLIError{Category: "server", ExitCode: ExitServer, Message: fmt.Sprintf("the account's time zone %q is not one this command knows", rep.Account.Timezone),
			Hint: "Choose another in Account › Personal Settings, or `p202 user update <id> --user-timezone <zone>`."}
	}

	// The bill first: a payout finding cites the spend its click was in.
	var book *spendBook
	if in.spend != "" {
		if book, err = rep.compareSpend(cmd, c, in, accountZone); err != nil {
			return err
		}
	}
	if in.payouts != "" {
		if err := rep.comparePayouts(cmd, c, in, accountZone, book); err != nil {
			return err
		}
	}
	sortFindings(rep.Findings)
	var files []string
	if in.packet != "" {
		if files, err = writePacket(in.packet, rep, in.preparedBy); err != nil {
			return err
		}
	}
	return rep.render(cmd, files)
}

func (rep *reconcileReport) compareSpend(cmd *cobra.Command, c *api.Client, in *reconcileJob, zone *time.Location) (*spendBook, error) {
	layout, _ := cmd.Flags().GetString("spend-date-format")
	level, bill, err := readBillLines(in.spend, in.billTable, in.billCols, strings.TrimSpace(layout), zone)
	if err != nil {
		return nil, err
	}
	part := &spendPart{File: in.spend, Lines: len(bill), Columns: columnsMeta(spendRoles, in.billCols), Level: level, Against: "spend_ledger"}
	for i, l := range bill {
		if l.bad != "" {
			rep.Findings = append(rep.Findings, unreadableFinding("spend", ruleSpendUnreadable, l.line, l.bad))
			continue
		}
		if part.From == "" || l.day < part.From {
			part.From = l.day
		}
		if l.day > part.To {
			part.To = l.day
		}
		if l.currency == "" {
			bill[i].currency = rep.Account.Currency
		}
	}
	if in.billCols[spendCurrencyRole.key].index < 0 {
		rep.Notes = append(rep.Notes, fmt.Sprintf("The spend file has no currency column: its amounts were read as %s, your account's currency.", rep.Account.Currency))
	}
	var held []heldSpend
	if in.ppcAccount != "" {
		if part.Name, err = recordName(c, "ppc-accounts", in.ppcAccount, "ppc_account_name", "ppc-account-id", "p202 ppc-account list"); err != nil {
			return nil, err
		}
		if held, err = fetchClickCosts(c, in.ppcAccount, part.From, part.To, rep.Account.Currency); err != nil {
			return nil, err
		}
		part.Against, part.Level = "click_cost", levelDay
		// One account's days: every line of the file is on it, whatever ad it names.
		for i := range bill {
			bill[i].ref = ""
		}
	} else if held, part.Name, err = fetchLedgerSpend(c, in.platform, level, part.From, part.To, bill); err != nil {
		return nil, err
	}
	book := buildSpendBook(part.Level, bill, held)
	rep.Findings = append(rep.Findings, book.judge(in.tolerance)...)
	rep.Spend = part
	return book, nil
}

func unreadableFinding(side, rule string, line int, why string) reconcileFinding {
	f := reconcileFinding{Side: side, Rule: rule, Explanation: fmt.Sprintf("Line %d was not compared: %s.", line, why)}
	_, f.Settle, _ = reconcileRuleInfo(rule)
	if side == "spend" {
		f.Lines = []int{line}
	} else {
		f.PayoutLines = []int{line}
	}
	return f
}

func (rep *reconcileReport) comparePayouts(cmd *cobra.Command, c *api.Client, in *reconcileJob, accountZone *time.Location, book *spendBook) error {
	zone := accountZone
	if tz, _ := cmd.Flags().GetString("timezone"); strings.TrimSpace(tz) != "" {
		var err error
		if zone, err = parseImportTimezone(tz); err != nil {
			return err
		}
	}
	rep.Zone = zone
	layout, _ := cmd.Flags().GetString("time-format")
	referrer := ""
	if importHasTokensIn(in.payoutTable, in.payoutCols[reconcileSubidRole.key].index) {
		var err error
		if referrer, err = installReferrerID(c); err != nil {
			return err
		}
	}
	lines, err := readPayoutLines(in.payouts, in.payoutTable, in.payoutCols, strings.TrimSpace(layout), zone, referrer, in.words)
	if err != nil {
		return err
	}
	if rep.From, rep.To, err = reconcileWindow(cmd, lines, zone, time.Now()); err != nil {
		return err
	}
	part := &payoutsPart{File: in.payouts, Lines: len(lines), Columns: columnsMeta(reconcilePayoutRoles, in.payoutCols)}
	if in.category != "" {
		if part.Name, err = recordName(c, "aff-networks", in.category, "aff_network_name", "aff-network-id", "p202 aff-network list"); err != nil {
			return err
		}
		part.Category, _ = strconv.ParseInt(in.category, 10, 64)
	}
	ours, err := fetchInstallSales(c, rep.From)
	if err != nil {
		return err
	}
	theirs := payoutSales(lines)
	pairs, left := matchSales(theirs, ours)
	more, facts, err := fetchClickSales(c, left, ours)
	if err != nil {
		return err
	}
	if len(more) > 0 {
		ours = append(ours, more...)
		var again []salePair
		again, left = matchSales(left, ours)
		pairs = append(pairs, again...)
	}

	clickAt := map[int64]int64{}
	for _, s := range ours {
		clickAt[s.clickID] = s.clickTime
	}
	for id, f := range facts {
		if !f.missing {
			clickAt[id] = f.at
		}
	}
	add := func(f reconcileFinding) {
		if f.Currency == "" {
			f.Currency = rep.Account.Currency
		}
		if at := clickAt[f.ClickID]; at > 0 {
			book.cite(&f, time.Unix(at, 0).In(accountZone).Format("2006-01-02"))
		}
		rep.Findings = append(rep.Findings, f)
	}
	for _, l := range lines {
		if l.bad != "" {
			add(unreadableFinding("payouts", ruleUnreadable, l.line, l.bad))
		}
	}
	categories := map[int64]int{}
	for _, p := range pairs {
		if p.ours.category > 0 {
			categories[p.ours.category]++
		}
		add(judgePair(p, in.tolerance))
	}
	same := map[int64][]*payoutSale{}
	for _, t := range theirs {
		same[t.first.clickID] = append(same[t.first.clickID], t)
	}
	for _, t := range left {
		add(judgeUnmatched(t, facts, same))
	}

	if part.Category == 0 && len(categories) == 1 {
		for id := range categories {
			part.Category = id
		}
		if part.Name, err = recordName(c, "aff-networks", strconv.FormatInt(part.Category, 10), "aff_network_name", "aff-network-id", "p202 aff-network list"); err != nil {
			return err
		}
		rep.Notes = append(rep.Notes, fmt.Sprintf("Every matched sale is in category %d (%s), so that is the category whose sales the file should have.", part.Category, part.Name))
	}
	if part.Category > 0 {
		// The file has a line for these, whatever it says.
		for _, l := range lines {
			for _, s := range ours {
				if l.bad != "" && ((l.txid != "" && l.txid == s.txid) || (l.txid == "" && l.clickID > 0 && l.clickID == s.clickID)) {
					s.taken = true
				}
			}
		}
		for _, f := range judgeUnpaidSales(ours, rep.From, rep.To, func(s *installSale) bool { return s.category == part.Category }) {
			add(f)
		}
	} else {
		why := "no line of the file matched a sale"
		if len(categories) > 1 {
			why = fmt.Sprintf("the matched sales are in %d categories", len(categories))
		}
		rep.Notes = append(rep.Notes, "Sales the network's file leaves out were not looked for: "+why+". Name the network's category with --aff-network-id (`p202 aff-network list`).")
	}
	if v, _ := cmd.Flags().GetString("time-to"); v == "" && time.Unix(rep.To+1, 0).In(zone).Format("15:04:05") != "00:00:00" {
		rep.Notes = append(rep.Notes, "The file's last day is not over, so sales after its last line were not looked for.")
	}
	if in.payoutCols[reconcileCurrencyRole.key].index < 0 {
		rep.Notes = append(rep.Notes, fmt.Sprintf("The payouts file has no currency column: its amounts were read as the currency each sale was recorded in (%s unless its postback stated another).", rep.Account.Currency))
	}
	if drift := clockDrift(pairs, zone); drift != 0 {
		rep.Notes = append(rep.Notes, fmt.Sprintf("The file's times are about %s %s than Prosper202's: it is probably written in another time zone, which moves the window's edges. Pass it with --timezone.",
			strings.TrimPrefix(formatHours(drift), "-"), map[bool]string{true: "earlier", false: "later"}[drift > 0]))
	}
	rep.Payouts = part
	return nil
}

func formatHours(d time.Duration) string {
	return strconv.FormatFloat(d.Hours(), 'f', -1, 64) + " hours"
}

// ─── Output ────────────────────────────────────────────────────────────

func moneyJSON(units *int64) interface{} {
	if units == nil {
		return nil
	}
	return json.Number(formatImportUnits(*units))
}

func (f reconcileFinding) row() map[string]interface{} {
	row := map[string]interface{}{
		"side": f.Side, "rule": f.Rule, "settle_with": f.Settle, "ours": moneyJSON(f.Ours), "theirs": moneyJSON(f.Theirs),
		"difference": moneyJSON(f.difference()), "currency": f.Currency, "explanation": f.Explanation,
		"payout_lines": f.PayoutLines, "spend_lines": f.Lines, "spend_day": nil, "recorded_spend": moneyJSON(f.RecordedSpend),
		"conv_id": nil, "click_id": nil, "conv_time": nil, "their_time": nil, "campaign_id": nil,
		"their_currency": nil, "subid": nil, "transaction_id": nil, "campaign": nil, "ad_id": nil, "platform_campaign_id": nil,
	}
	for key, v := range map[string]int64{"conv_id": f.ConvID, "click_id": f.ClickID, "conv_time": f.ConvTime, "their_time": f.TheirTime, "campaign_id": f.CampaignID} {
		if v > 0 {
			row[key] = v
		}
	}
	for key, v := range map[string]string{"spend_day": f.Day, "their_currency": f.TheirCurrency, "subid": f.Subid, "transaction_id": f.TransactionID,
		"campaign": f.Campaign, "ad_id": f.AdID, "platform_campaign_id": f.PlatformRef} {
		if v != "" {
			row[key] = v
		}
	}
	for _, key := range []string{"payout_lines", "spend_lines"} {
		if lines, _ := row[key].([]int); lines == nil {
			row[key] = []int{}
		}
	}
	return row
}

// ruleTotal is what one rule found on one side, in one currency.
type ruleTotal struct {
	Side, Rule, Settle, What, Currency string
	Count                              int
	Ours, Theirs, Difference           int64
}

func (rep *reconcileReport) totals(side string) []ruleTotal {
	var out []ruleTotal
	at := map[string]int{}
	for i := range rep.Findings {
		f := &rep.Findings[i]
		if f.Side != side {
			continue
		}
		key := f.Rule + "\x00" + f.Currency
		if _, ok := at[key]; !ok {
			_, settle, what := reconcileRuleInfo(f.Rule)
			at[key] = len(out)
			out = append(out, ruleTotal{Side: side, Rule: f.Rule, Settle: settle, What: what, Currency: f.Currency})
		}
		t := &out[at[key]]
		t.Count++
		if d := f.difference(); d != nil {
			t.Ours += *f.Ours
			t.Theirs += *f.Theirs
			t.Difference += *d
		}
	}
	return out
}

func (rep *reconcileReport) summary(side string) []map[string]interface{} {
	out := []map[string]interface{}{}
	for _, t := range rep.totals(side) {
		out = append(out, map[string]interface{}{"rule": t.Rule, "count": t.Count, "currency": t.Currency, "settle_with": t.Settle, "meaning": t.What,
			"ours": moneyJSON(&t.Ours), "theirs": moneyJSON(&t.Theirs), "difference": moneyJSON(&t.Difference)})
	}
	return out
}

func (rep *reconcileReport) meta(packet []string) map[string]interface{} {
	meta := map[string]interface{}{"notes": append([]string{}, rep.Notes...)}
	if p := rep.Payouts; p != nil {
		meta["payouts"] = map[string]interface{}{"file": p.File, "lines": p.Lines, "columns": p.Columns, "aff_network_id": nil, "aff_network_name": nil,
			"time_from": rep.From, "time_to": rep.To, "timezone": rep.Zone.String(), "summary": rep.summary("payouts")}
		if p.Category > 0 {
			meta["payouts"].(map[string]interface{})["aff_network_id"] = p.Category
			meta["payouts"].(map[string]interface{})["aff_network_name"] = p.Name
		}
	}
	if s := rep.Spend; s != nil {
		meta["spend"] = map[string]interface{}{"file": s.File, "lines": s.Lines, "columns": s.Columns, "compared_by": s.Level, "against": s.Against,
			"name": s.Name, "day_from": s.From, "day_to": s.To, "timezone": rep.Account.Timezone, "summary": rep.summary("spend")}
	}
	if packet != nil {
		meta["packet"] = packet
	}
	return meta
}

func (rep *reconcileReport) render(cmd *cobra.Command, packet []string) error {
	all, _ := cmd.Flags().GetBool("all")
	rows := []map[string]interface{}{}
	for _, f := range rep.Findings {
		if all || f.Settle != "" {
			rows = append(rows, f.row())
		}
	}
	data, err := json.Marshal(map[string]interface{}{"data": rows, "meta": rep.meta(packet)})
	if err != nil {
		return fmt.Errorf("encoding the comparison: %w", err)
	}
	opts := renderOpts()
	if len(opts.Fields) == 0 && !opts.CSV {
		opts.Fields = reconcileColumns
	}
	if err := output.RenderWith(data, opts); err != nil {
		return err
	}
	for _, line := range rep.words() {
		noteForPeople(cmd, line)
	}
	if packet != nil {
		noteForPeople(cmd, "Wrote "+strings.Join(packet, ", ")+".")
	}
	return nil
}

// words are the lines under the table: what was compared, what agreed, what each rule adds up to.
func (rep *reconcileReport) words() []string {
	var out []string
	part := func(side, head string) {
		out = append(out, head)
		for _, t := range rep.totals(side) {
			money := ""
			if t.Difference != 0 {
				money = fmt.Sprintf(", %s %s", formatImportUnits(t.Difference), t.Currency)
			}
			out = append(out, fmt.Sprintf("  %-22s %d%s: %s", t.Rule, t.Count, money, t.What))
		}
	}
	if p := rep.Payouts; p != nil {
		name := "the network"
		if p.Name != "" {
			name = p.Name
		}
		stamp := func(at int64) string { return time.Unix(at, 0).In(rep.Zone).Format("2006-01-02 15:04") }
		part("payouts", fmt.Sprintf("Payouts from %s: %d line(s) against your conversions, %s to %s (%s).", name, p.Lines, stamp(rep.From), stamp(rep.To), rep.Zone))
	}
	if s := rep.Spend; s != nil {
		against := "your spend ledger"
		if s.Against == "click_cost" {
			against = "what your clicks cost"
		}
		part("spend", fmt.Sprintf("Spend from %s: %d line(s) against %s by %s, %s to %s.", s.Name, s.Lines, against, s.Level, s.From, s.To))
	}
	for _, n := range rep.Notes {
		out = append(out, "Note: "+n)
	}
	return out
}

func newReconcileCmd() *cobra.Command {
	cmd := &cobra.Command{
		Use:   "reconcile",
		Short: "Compare a network's payouts and an ad platform's bill with what Prosper202 recorded",
		Long: "Reads the conversion report your network exports (--payouts), the daily spend report your ad\n" +
			"platform exports (--spend), or both, and lists where they and Prosper202 disagree, each\n" +
			"difference with the lines and the conversion it comes from. It changes nothing.\n\n" +
			"Payouts are matched by transaction id, then by the click the subid names. Rules:\n" +
			"  not_paid              you recorded the sale, the file does not have it\n" +
			"  amount_differs        both have it, at different amounts\n" +
			"  reversed_by_network   the network reversed or refused a sale you count\n" +
			"  duplicate_in_file     the file lists one sale more than once\n" +
			"  click_unknown         the file names a click you do not have\n" +
			"  click_differs         the transaction id is on another click here\n" +
			"  currency_differs      the amounts are in different currencies\n" +
			"  not_recorded, not_counted, deleted_here, reversed_here\n" +
			"                        the network reports a sale Prosper202 does not count\n\n" +
			"Spend is compared per ad and day (or per campaign and day, or per day: the finest id the\n" +
			"file has) with the spend ledger, `p202 spend list`; with --ppc-account-id it is compared per\n" +
			"day with what that account's clicks cost. Rules: spend_differs, spend_not_recorded,\n" +
			"spend_not_billed, spend_currency_differs. An ad whose days differ and whose total agrees is\n" +
			"not a difference: the platform counts its days in another time zone.\n\n" +
			"ours is Prosper202's figure, theirs the file's, difference ours less theirs. A payout\n" +
			"difference also names the bill's lines its click was in when both files are given.\n\n" +
			"Columns are found by their header (the flags override). The window is the days the payouts\n" +
			"file spans, or --time-from and --time-to. The file should cover it whole, or a sale it leaves\n" +
			"out reads as not paid.\n\n" +
			"--packet <directory> writes what to send: network.html and platform.html, one page for each\n" +
			"side with the differences it can settle, and findings.csv, every row with its sources, for you.\n" +
			"The network's page says nothing of your spend.",
		Example: "  p202 reconcile --payouts network-november.csv\n" +
			"  p202 reconcile --payouts network-november.csv --spend ads-november.csv --packet november-dispute\n" +
			"  p202 reconcile --spend google.csv --ppc-account-id 4 --spend-column 'Cost (USD)'\n" +
			"  p202 reconcile --payouts export.csv --status-as 'scrubbed=unpaid' --timezone America/New_York --json",
		Args: cobra.NoArgs,
		RunE: runReconcile,
	}
	f := cmd.Flags()
	f.String("payouts", "", "The network's conversion report: CSV with a header row, or a JSON array")
	f.String("spend", "", "The ad platform's daily spend report: CSV with a header row, or a JSON array")
	f.String("aff_network_id", "", "The category the payouts file is for (from `p202 aff-network list`; default: the one every matched sale is in)")
	f.String("platform", "", "The spend ledger's platform the spend file is for, e.g. openai_ads (default: the only one)")
	f.String("ppc_account_id", "", "Compare the spend file with this traffic source account's click costs (from `p202 ppc-account list`), not the spend ledger")
	f.String("time-from", "", "First day of the payouts (YYYY-MM-DD in --timezone) or unix second (default: the file's first)")
	f.String("time-to", "", "Last day of the payouts, or unix second (default: the file's last)")
	f.String("timezone", "", "Zone the network writes its times in: UTC, an IANA name, or -05:00 (default: your account's)")
	f.String("tolerance", "0.01", "Differences up to this amount count as equal")
	f.StringArray("status-as", nil, "What a word of the status column means: '<word>=paid', '=pending' or '=unpaid' (repeatable)")
	f.String("time-format", "", "Go time layout of the payouts' time column, e.g. '01/02/2006 15:04' (default: unix or ISO dates)")
	f.String("spend-date-format", "", "Go time layout of the spend file's day column, e.g. '01/02/2006' (default: ISO dates)")
	for _, r := range reconcilePayoutRoles {
		f.String(r.flag, "", "Header of the payouts file's "+r.label+" column (default: found by name)")
	}
	for _, r := range spendRoles {
		f.String(r.flag, "", "Header of the spend file's "+r.label+" column (default: found by name)")
	}
	f.String("packet", "", "Write the pages to send and a CSV of every finding into this directory")
	f.String("prepared-by", "", "Your name or company, printed on the packet's pages")
	f.Bool("all", false, "Also list what agrees, is pending or is at the window's edge")
	return cmd
}

func init() {
	rootCmd.AddCommand(newReconcileCmd())
}
