package cmd

import (
	"bufio"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"strings"
	"unicode/utf8"

	"github.com/spf13/cobra"

	"p202/internal/api"
)

// trackingLinkMax is TrackingLinkLint::MAX_LINKS: the links one check takes.
const trackingLinkMax = 300

// The v3 HTTP intake bounds the encoded request, including JSON escaping.
const trackingLinkRequestMaxBytes = 1_048_576

// trackingLinkPlatforms is TrackingLinkLint::PLATFORMS' keys.
var trackingLinkPlatforms = []string{"google", "microsoft", "meta", "tiktok", "linkedin"}

type checkedTrackingLink struct {
	Link   string `json:"link"`
	Kind   string `json:"kind"`
	Status string `json:"status"`
	Issues []struct {
		Severity string  `json:"severity"`
		Code     string  `json:"code"`
		Text     string  `json:"text"`
		Fix      *string `json:"fix"`
		// Count is how many times the problem is in the link; the text says so too.
		Count int `json:"count"`
	} `json:"issues"`
	Fixed    *string `json:"fixed"`
	Platform *string `json:"platform"`
	Tracker  *struct {
		TrackerID     int     `json:"tracker_id"`
		PublicID      int     `json:"tracker_id_public"`
		Campaign      *string `json:"campaign"`
		TrafficSource *string `json:"traffic_source"`
	} `json:"tracker"`
}

type trackingLinkCheck struct {
	Data struct {
		Counts struct {
			Break int `json:"break"`
			Warn  int `json:"warn"`
			OK    int `json:"ok"`
		} `json:"counts"`
		Total int                   `json:"total"`
		Links []checkedTrackingLink `json:"links"`
	} `json:"data"`
}

// trackingLinkLines reads the links of a file or stdin as Setup › Check Links
// reads its box: one a line, blank lines and # comments left out.
func trackingLinkLines(r io.Reader) ([]string, error) {
	var links []string
	sc := bufio.NewScanner(r)
	sc.Buffer(make([]byte, 64*1024), 1024*1024)
	for sc.Scan() {
		line := strings.TrimSpace(strings.TrimPrefix(sc.Text(), "\ufeff"))
		if line == "" || strings.HasPrefix(line, "#") {
			continue
		}
		links = append(links, line)
	}
	return links, sc.Err()
}

// trackingLinkMaxBytes is TrackingLinkLint::MAX_LINK_BYTES: a longer link comes back cut, with "…".
const trackingLinkMaxBytes = 8192

// trackingLinkCheckAnswers says whether check is an answer for links, in order: one entry
// a link, each naming the link sent. The server echoes a link as it read it, so a link
// that was not UTF-8 is compared as JSON carried it, and one over trackingLinkMaxBytes
// by the start the server kept.
func trackingLinkCheckAnswers(check trackingLinkCheck, links []string) bool {
	if len(check.Data.Links) != len(links) {
		return false
	}
	for i, sent := range links {
		got := check.Data.Links[i].Link
		if !utf8.ValidString(sent) {
			// JSON carried each byte that is not UTF-8 as U+FFFD, as ranging does.
			var b strings.Builder
			for _, r := range sent {
				b.WriteRune(r)
			}
			sent = b.String()
		}
		if got == sent {
			continue
		}
		start := strings.TrimSuffix(got, "…")
		if len(sent) <= trackingLinkMaxBytes || start == got || !strings.HasPrefix(sent, start) {
			return false
		}
	}
	return true
}

func newTrackerCheckLinksCmd() *cobra.Command {
	cmd := &cobra.Command{
		Use:   "check-links [link...]",
		Short: "Check tracking links before they go into an ad platform",
		Long: "Checks each link, tracking template ({lpurl}?...) or final URL suffix (a=1&b=2) the way\n" +
			"Google Ads, Microsoft Ads, Meta, TikTok or LinkedIn will be handed it: invisible characters\n" +
			"from copying, a second ?, parameters after #, an unencoded link inside a parameter, a click id\n" +
			"fixed to one value (gclid=Cj0... pasted from one click), another platform's macros, utm\n" +
			"parameters in the wrong case or missing, a name sent with brackets ([]=, a list to PHP),\n" +
			"utm values Google Analytics files in the wrong channel or spells two ways across the links.\n" +
			"A link that carries t202id is held to your\n" +
			"trackers: whether it names one, whether its campaign is live, whether it carries the\n" +
			"variables its traffic source passes, and t202kw.\n\n" +
			"Each link is ok, warn or break, with each issue and the link with every fix made, when that\n" +
			"no longer breaks. Give the links as arguments, with --link (repeat it), or one a line with\n" +
			"--file (- reads stdin); blank lines and # comments are skipped. At most 300 links and 1 MiB of encoded JSON at once.\n" +
			"--platform reads them as that platform's; left out, each link's platform is told from its\n" +
			"macros or utm_source.\n" +
			"Reads only and stores nothing; exits 0 whatever is found: read `counts` or each `status`\n" +
			"under --json. --quiet prints each link with its fixes made, one a line, and a link that\n" +
			"still breaks as a # comment.",
		Example: "  p202 tracker check-links 'https://example.com/lp?utm_source=google&gclid=Cj0KCQiA'\n" +
			"  p202 tracker check-links --platform google --file links.txt --json\n" +
			"  pbpaste | p202 tracker check-links --file -",
		RunE: func(cmd *cobra.Command, args []string) error {
			links := append([]string{}, args...)
			flagLinks, _ := cmd.Flags().GetStringArray("link")
			links = append(links, flagLinks...)
			if file, _ := cmd.Flags().GetString("file"); file != "" {
				var read []string
				var err error
				if file == "-" {
					if isTerminal(os.Stdin) {
						return validationError("--file - reads the links from stdin, and stdin is a terminal").
							WithHint("Pipe the links in (`pbpaste | p202 tracker check-links --file -`) or give a file's path.")
					}
					read, err = trackingLinkLines(os.Stdin)
				} else {
					f, openErr := os.Open(file)
					if openErr != nil {
						e := validationError("cannot read --file: %v", openErr).
							WithHint("Give the path of a text file with one link a line, or - for stdin.")
						e.Cause = openErr
						return e
					}
					read, err = trackingLinkLines(f)
					if cerr := f.Close(); err == nil {
						err = cerr
					}
				}
				if err != nil {
					e := validationError("cannot read --file: %v", err).
						WithHint("Put one link a line; a line longer than 1 MB is not a link.")
					e.Cause = err
					return e
				}
				links = append(links, read...)
			}
			if len(links) == 0 {
				return validationError("no links to check").
					WithHint("Give links as arguments, with --link, or one a line with --file (- for stdin).")
			}
			if len(links) > trackingLinkMax {
				return validationError("%d links given; at most %d are checked at once", len(links), trackingLinkMax).
					WithHint("Split them into runs of %d or fewer.", trackingLinkMax)
			}
			body := map[string]interface{}{"links": links}
			if platform, _ := cmd.Flags().GetString("platform"); platform != "" {
				body["platform"] = platform
			}
			encoded, err := json.Marshal(body)
			if err != nil {
				return fmt.Errorf("encode link check request: %w", err)
			}
			if len(encoded) > trackingLinkRequestMaxBytes {
				return validationError("the encoded link batch exceeds 1 MiB").
					WithHint("Split the links into smaller batches to fit the encoded request limit.")
			}
			c, err := api.NewFromConfig()
			if err != nil {
				return err
			}
			data, err := c.Post("trackers/check-links", body)
			if err != nil {
				var apiErr *api.APIError
				if errors.As(err, &apiErr) && (apiErr.Status == 404 || apiErr.Status == 405) &&
					!c.SupportsCapability("features", "tracking_link_check") && c.CapabilitiesError() == nil {
					return withHint(err, "This server has no link check (capabilities features.tracking_link_check, Prosper202 1.9.81 and later): upgrade Prosper202.")
				}
				return setupRequestError(c, err, "Setup > Check Links")
			}
			if setupMachineOutput() {
				return render(data)
			}
			var check trackingLinkCheck
			if err := json.Unmarshal(data, &check); err != nil || !trackingLinkCheckAnswers(check, links) {
				return &CLIError{Category: "server", ExitCode: ExitServer,
					Message: fmt.Sprintf("the server's answer is not a check of the %d links sent (%v)", len(links), err),
					Hint:    "Check the server with `p202 system health`; rerun with --json to see what it sent."}
			}
			if quietOutput {
				for _, l := range check.Data.Links {
					switch {
					case l.Fixed != nil:
						fmt.Println(*l.Fixed)
					case l.Status == "break":
						// Still broken with every fix made: a comment, so the list keeps one
						// line per link and --file skips it when read back.
						fmt.Println("# still breaks: " + l.Link)
					default:
						fmt.Println(l.Link)
					}
				}
				return nil
			}
			printTrackingLinkCheck(os.Stdout, check)
			return nil
		},
	}
	cmd.Flags().StringArray("link", nil, "A link to check; repeat the flag for each (commas are part of a link, so it does not split on them)")
	cmd.Flags().String("file", "", "Read the links from this file, one a line (- for stdin)")
	cmd.Flags().String("platform", "", "Read the links as this ad platform's (its macros, click id, source and medium): {values}. Left out, each link's is told from the link")
	enumFlag(cmd, "platform", newEnum(trackingLinkPlatforms))
	return cmd
}

// printTrackingLinkCheck prints the check as the page lays it out, as text.
func printTrackingLinkCheck(w io.Writer, check trackingLinkCheck) {
	counts := check.Data.Counts
	fmt.Fprintf(w, "%d link(s): %d break, %d warn, %d ok\n", check.Data.Total, counts.Break, counts.Warn, counts.OK)
	for i, l := range check.Data.Links {
		fmt.Fprintf(w, "\n%d. %s  %s\n", i+1, strings.ToUpper(l.Status), l.Link)
		if l.Tracker != nil {
			campaign, source := "(no campaign)", "(no traffic source)"
			if l.Tracker.Campaign != nil {
				campaign = *l.Tracker.Campaign
			}
			if l.Tracker.TrafficSource != nil {
				source = *l.Tracker.TrafficSource
			}
			fmt.Fprintf(w, "   Tracker %d (t202id=%d): %s, %s\n", l.Tracker.TrackerID, l.Tracker.PublicID, campaign, source)
		}
		for _, issue := range l.Issues {
			fmt.Fprintf(w, "   [%s] %s\n", issue.Severity, issue.Text)
			if issue.Fix != nil {
				fmt.Fprintf(w, "          Fix: %s\n", *issue.Fix)
			}
		}
		if l.Fixed != nil {
			fmt.Fprintf(w, "   Fixed: %s\n", *l.Fixed)
		}
	}
}
