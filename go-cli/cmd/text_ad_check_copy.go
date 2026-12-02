package cmd

import (
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"strconv"
	"strings"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

// The platforms POST /text-ads/check-copy checks for (AdCopyCheck::PLATFORMS).
var adCopyPlatforms = []string{"google", "microsoft", "meta", "tiktok", "linkedin"}

// What an unlabelled line of pasted copy is read as.
var adCopyUnlabeledAs = []string{"auto", "headline", "description", "primary_text"}

const (
	adCopyMaxKeywords = 5
	adCopyMaxAds      = 300
	adCopyMaxLines    = 10_000
	adCopyMaxBytes    = 1_000_000
	// text_ad_id is a MEDIUMINT UNSIGNED column.
	adCopyMaxTextAdID = 16_777_215
)

// adCopyCheck is the part of the answer the text output prints.
type adCopyCheck struct {
	Data struct {
		Format  string `json:"format"`
		Summary struct {
			Ads           int `json:"ads"`
			Lines         int `json:"lines"`
			LinesToFix    int `json:"lines_to_fix"`
			LinesToCheck  int `json:"lines_to_check"`
			OverHardLimit int `json:"over_hard_limit"`
			CutOff        int `json:"cut_off"`
			AdProblems    int `json:"ad_problems"`
		} `json:"summary"`
		Ads []struct {
			Label    string        `json:"label"`
			TextAdID *int          `json:"text_ad_id"`
			Issues   []adCopyIssue `json:"issues"`
			Lines    []adCopyLine  `json:"lines"`
		} `json:"ads"`
		Skipped       []string `json:"skipped"`
		AdsNotChecked int      `json:"ads_not_checked"`
	} `json:"data"`
}

type adCopyIssue struct {
	Severity string  `json:"severity"`
	Code     string  `json:"code"`
	What     string  `json:"what"`
	Fix      *string `json:"fix"`
}

type adCopyLine struct {
	Role   string `json:"role"`
	Index  int    `json:"index"`
	Text   string `json:"text"`
	Pin    *int   `json:"pin"`
	Counts []struct {
		Platform string `json:"platform"`
		Count    int    `json:"count"`
		Limit    int    `json:"limit"`
		Over     int    `json:"over"`
	} `json:"counts"`
	Status             string        `json:"status"`
	Issues             []adCopyIssue `json:"issues"`
	Suggested          *string       `json:"suggested"`
	SuggestedStillOver int           `json:"suggested_still_over"`
}

// adCopyCheckBody builds the request from the flags, refusing what the server
// would refuse before any request is made.
func adCopyCheckBody(cmd *cobra.Command) (map[string]interface{}, error) {
	copyText, _ := cmd.Flags().GetString("copy")
	file, _ := cmd.Flags().GetString("file")
	ids, _ := cmd.Flags().GetStringSlice("text-ad-id")
	all, _ := cmd.Flags().GetBool("all")
	platforms, _ := cmd.Flags().GetStringSlice("platform")
	keywords, _ := cmd.Flags().GetStringArray("keyword")
	unlabeledAs, _ := cmd.Flags().GetString("unlabeled-as")

	var sources []string
	if cmd.Flags().Changed("copy") {
		sources = append(sources, "--copy")
	}
	if cmd.Flags().Changed("file") {
		sources = append(sources, "--file")
	}
	if cmd.Flags().Changed("text-ad-id") {
		sources = append(sources, "--text-ad-id")
	}
	if all {
		sources = append(sources, "--all")
	}
	if len(sources) != 1 {
		msg := "give the copy to check with --copy or --file, or saved text ads with --text-ad-id or --all"
		if len(sources) > 1 {
			msg = "give one of --copy, --file, --text-ad-id or --all, not " + strings.Join(sources, " and ")
		}
		return nil, validationError("%s", msg).
			WithHint("Paste copy with --copy \"H1: …\" or --file ads.csv (- for stdin); check what Setup > Text Ads holds with --all, or one ad with --text-ad-id (from `p202 text-ad list`).")
	}

	body := map[string]interface{}{}
	for _, p := range platforms {
		if !containsString(adCopyPlatforms, p) {
			return nil, validationError("--platform %q is not one of %s", p, strings.Join(adCopyPlatforms, ", ")).
				WithHint("Repeat --platform (or comma-separate) for each; leave it out to check for all five.")
		}
	}
	if len(platforms) > 0 {
		body["platforms"] = platforms
	}
	if len(keywords) > adCopyMaxKeywords {
		return nil, validationError("at most %d --keyword values, %d given", adCopyMaxKeywords, len(keywords)).
			WithHint("Check the keywords that matter most to the ad group, five at a time.")
	}
	for _, k := range keywords {
		if strings.TrimSpace(k) == "" {
			return nil, validationError("--keyword is empty").WithHint("Give a word or phrase, such as --keyword \"trail shoes\".")
		}
	}
	if len(keywords) > 0 {
		body["keywords"] = keywords
	}
	if cmd.Flags().Changed("unlabeled-as") {
		if !containsString(adCopyUnlabeledAs, unlabeledAs) {
			return nil, validationError("--unlabeled-as %q is not one of %s", unlabeledAs, strings.Join(adCopyUnlabeledAs, ", ")).
				WithHint("auto reads a line of 30 characters or fewer as a headline and a longer one as a description.")
		}
		if sources[0] == "--text-ad-id" || sources[0] == "--all" {
			return nil, validationError("--unlabeled-as applies to pasted copy only").
				WithHint("A saved text ad has its headline and description; drop --unlabeled-as.")
		}
		body["unlabeled_as"] = unlabeledAs
	}

	switch sources[0] {
	case "--copy":
		body["copy"] = copyText
	case "--file":
		var data []byte
		var err error
		if file == "-" {
			data, err = io.ReadAll(io.LimitReader(os.Stdin, adCopyMaxBytes+1))
		} else {
			data, err = readFileLimited(file, adCopyMaxBytes+1)
		}
		if err != nil {
			refused := validationError("reading %s: %v", file, err)
			refused.Cause = err
			return nil, refused.WithHint("Give a readable text or CSV file, or - to read the copy from stdin.")
		}
		if len(data) > adCopyMaxBytes {
			return nil, validationError("%s is over %d bytes", file, adCopyMaxBytes).
				WithHint("Split the copy and check each part.")
		}
		body["copy"] = string(data)
	case "--text-ad-id":
		if len(ids) > adCopyMaxAds {
			return nil, validationError("at most %d --text-ad-id values, %d given", adCopyMaxAds, len(ids)).
				WithHint("Check every saved text ad with --all, or %d at a time.", adCopyMaxAds)
		}
		list := make([]int, 0, len(ids))
		for _, raw := range ids {
			id, err := validateID(raw)
			if err != nil {
				return nil, err
			}
			n, err := strconv.Atoi(id)
			if err != nil || n < 1 || n > adCopyMaxTextAdID {
				return nil, validationError("--text-ad-id %q is not a text ad id (1 to %d)", raw, adCopyMaxTextAdID).
					WithHint("Ids are listed by `p202 text-ad list`.")
			}
			list = append(list, n)
		}
		body["text_ad_ids"] = list
	case "--all":
		body["all_text_ads"] = true
	}
	return body, nil
}

func readFileLimited(path string, limit int64) ([]byte, error) {
	f, err := os.Open(path)
	if err != nil {
		return nil, err
	}
	defer func() { _ = f.Close() }()
	return io.ReadAll(io.LimitReader(f, limit))
}

func newTextAdCheckCopyCmd() *cobra.Command {
	cmd := &cobra.Command{
		Use:   "check-copy",
		Short: "Check ad copy against Google, Microsoft, Meta, TikTok and LinkedIn limits and rules (Setup > Check Ad Copy)",
		Long: "Checks pasted ad copy, or your saved text ads, against each platform's character\n" +
			"limits and its style and policy rules, and suggests a tidied line where a safe change\n" +
			"exists. Nothing is stored, and no AI model is asked: the checks are rules.\n\n" +
			"Copy is read as labelled lines (H1: …, D1: …, Path1: …, Primary text: …, [pin 1], a\n" +
			"line of --- between ads), unlabelled lines, or an export with Headline and Description\n" +
			"columns (Google Ads Editor, Microsoft Advertising bulk, CSV, tab- or semicolon-separated).\n" +
			"Google Ads and Microsoft Advertising refuse a headline over 30 characters, a description\n" +
			"over 90 and a path over 15, a double-width character counting as 2, and TikTok ad text\n" +
			"over 100, counted the same way; Meta and LinkedIn cut longer text off. Each line is fix\n" +
			"(refused or disapproved as written), check (worth a look) or fits.\n\n" +
			"The command exits 0 whatever was found; read summary.lines_to_fix under --json.\n" +
			"Needs a role with access_to_setup_section; a read-only key may run it.",
		Example: "  p202 text-ad check-copy --copy \"H1: Trail Running Shoes\n" +
			"D1: Grip that holds on wet rock.\"\n" +
			"  p202 text-ad check-copy --file ads-export.csv --platform google --keyword \"trail shoes\"\n" +
			"  pbpaste | p202 text-ad check-copy --file -\n" +
			"  p202 text-ad check-copy --all --json",
		Args: cobra.NoArgs,
		RunE: func(cmd *cobra.Command, args []string) error {
			body, err := adCopyCheckBody(cmd)
			if err != nil {
				return err
			}
			c, err := api.NewFromConfig()
			if err != nil {
				return err
			}
			data, err := c.Post("text-ads/check-copy", body)
			if err != nil {
				var apiErr *api.APIError
				if errors.As(err, &apiErr) && apiErr.Status == 404 && !c.SupportsCapability("features", "ad_copy_check") && c.CapabilitiesError() == nil {
					return withHint(err, "This server has no ad copy check (capabilities features.ad_copy_check): upgrade Prosper202 to 1.9.81 or later.")
				}
				return setupRequestError(c, err, "Setup > Check Ad Copy")
			}
			if setupMachineOutput() || quietOutput {
				return render(data)
			}
			return printAdCopyCheck(data)
		},
	}
	cmd.Flags().String("copy", "", "The copy to check: labelled lines (H1:, D1:, Path1:) or an export")
	cmd.Flags().String("file", "", "Read the copy from a file (- for stdin), such as a CSV export")
	cmd.Flags().StringSlice("text-ad-id", nil, "A saved text ad to check (from `p202 text-ad list`); repeat or comma-separate")
	cmd.Flags().Bool("all", false, "Check every saved text ad (the first 300)")
	cmd.Flags().StringSlice("platform", nil, "A platform to check for: "+strings.Join(adCopyPlatforms, ", ")+"; repeat or comma-separate (default all)")
	cmd.Flags().StringArray("keyword", nil, "A keyword the headlines should carry; repeat for each, at most 5")
	cmd.Flags().String("unlabeled-as", "auto", "What a line with no label is: "+strings.Join(adCopyUnlabeledAs, ", "))
	return cmd
}

// printAdCopyCheck prints the answer as text: a summary, then each ad's lines
// with their counts, issues and suggested rewrite.
func printAdCopyCheck(data []byte) error {
	var check adCopyCheck
	if err := json.Unmarshal(data, &check); err != nil {
		return &CLIError{Category: "server", ExitCode: ExitServer,
			Message: fmt.Sprintf("the server's answer is not an ad copy check (%v)", err),
			Hint:    "Check the server with `p202 system health`; rerun with --json to see what it sent."}
	}
	d := check.Data
	fmt.Printf("%d ads, %d lines: %d to fix, %d to check (%d over a hard limit, %d cut off), %d ad problems\n",
		d.Summary.Ads, d.Summary.Lines, d.Summary.LinesToFix, d.Summary.LinesToCheck,
		d.Summary.OverHardLimit, d.Summary.CutOff, d.Summary.AdProblems)
	for _, s := range d.Skipped {
		fmt.Printf("Not read: %s\n", s)
	}
	if d.AdsNotChecked > 0 {
		fmt.Printf("%d more ads were not checked (at most %d ads and %d lines at a time)\n", d.AdsNotChecked, adCopyMaxAds, adCopyMaxLines)
	}
	printIssues := func(indent string, issues []adCopyIssue) {
		for _, i := range issues {
			line := fmt.Sprintf("%s%s %s: %s", indent, i.Severity, i.Code, i.What)
			if i.Fix != nil && *i.Fix != "" {
				line += ". " + *i.Fix
			}
			fmt.Println(line)
		}
	}
	for _, ad := range d.Ads {
		label := ad.Label
		if ad.TextAdID != nil {
			label = fmt.Sprintf("%s (text ad %d)", label, *ad.TextAdID)
		}
		fmt.Printf("\n%s\n", label)
		printIssues("  ", ad.Issues)
		for _, l := range ad.Lines {
			var counts []string
			seen := map[string]bool{}
			for _, c := range l.Counts {
				s := fmt.Sprintf("%d/%d", c.Count, c.Limit)
				if !seen[s] {
					seen[s] = true
					counts = append(counts, s)
				}
			}
			name := fmt.Sprintf("%s %d", strings.ReplaceAll(l.Role, "_", " "), l.Index)
			if l.Pin != nil {
				name += fmt.Sprintf(" [pin %d]", *l.Pin)
			}
			fmt.Printf("  %-5s %-16s %-9s %s\n", l.Status, name, strings.Join(counts, " "), l.Text)
			printIssues("        ", l.Issues)
			if l.Suggested != nil {
				over := ""
				if l.SuggestedStillOver > 0 {
					over = fmt.Sprintf(" (still %d over)", l.SuggestedStillOver)
				}
				fmt.Printf("        suggested: %s%s\n", *l.Suggested, over)
			}
		}
	}
	return nil
}
