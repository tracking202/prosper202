package cmd

import (
	"encoding/json"
	"errors"
	"fmt"
	"strings"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

// "Is my tracking working?" (/setup/tracking-check on the server, Help's
// panel of the same name): health reads what the account's records say,
// check records a test click and conversion through the install's own
// endpoints and reads them back.

const trackingCheckEndpoint = "setup/tracking-check"

var setupCmd = &cobra.Command{
	Use:   "setup",
	Short: "First-run steps, and whether tracking works",
	Long: "  p202 setup health    the latest click, postback and conversion, the cron job, the postback\n" +
		"                       queue and the tracking domain, in one answer; nothing is sent\n" +
		"  p202 setup audit     every link, offer, redirector and landing page looked over, with the\n" +
		"                       problems that lose money first; changes nothing\n" +
		"  p202 setup progress  how far this account is from its first conversion, and the next step\n" +
		"  p202 setup check     records a test click and conversion and reads both back; with --url,\n" +
		"                       through the postback or pixel URL you gave a network",
}

type trackingCheckStep struct {
	ID      string `json:"id"`
	Status  string `json:"status"`
	Message string `json:"message"`
}

func hintTrackingCheckError(c *api.Client, err error) error {
	var apiErr *api.APIError
	if errors.As(err, &apiErr) {
		switch {
		case apiErr.Status == 404 && !c.SupportsCapability("features", "tracking_check") && c.CapabilitiesError() == nil:
			return withHint(err, "This server has no tracking check (capabilities features.tracking_check): upgrade Prosper202, or follow one tracker's link with `p202 conversion simulate`.")
		case apiErr.Status == 422 && apiErr.FieldErrors["url"] != "":
			return withHint(err, "Pass a postback or pixel URL of this install, as `p202 conversion postback-url` or `p202 conversion pixel` prints it, with your network's macros in it and in single quotes.")
		case refusalStatus(apiErr) == 409 && strings.Contains(apiErr.Message, "one at a time"):
			return withHint(err, "Nothing was recorded. Wait a minute, then run `p202 setup check` again; `p202 setup health` shows the last check now.")
		case apiErr.Status == 429 && apiErr.RetryAfter > 0:
			return withHint(err, "Nothing was recorded. Wait %d seconds, then run `p202 setup check` again; `p202 setup health` shows the last check now.", apiErr.RetryAfter)
		case apiErr.Status == 403 && strings.Contains(apiErr.Message, "scope"):
			return withHint(err, "`p202 setup check` makes a category, a campaign, a tracker, a click and a conversion under a test account, so its key needs setup, aff-networks, campaigns, trackers, clicks and conversions with :write. `p202 setup health` needs setup:read, clicks:read and conversions:read.")
		}
	}
	return setupRequestError(c, err, "Help > Is my tracking working?")
}

// printTrackingSteps prints one line per step or check, worst named first by the caller's order.
func printTrackingSteps(steps []trackingCheckStep) {
	for _, s := range steps {
		fmt.Printf("%-9s %-15s %s\n", s.Status, s.ID, s.Message)
	}
}

func trackingAnswerError(err error) error {
	return &CLIError{Category: "server", ExitCode: ExitServer,
		Message: fmt.Sprintf("the server's answer is not a tracking check (%v)", err),
		Hint:    "Check the server with `p202 system health`; rerun with --json to see what it sent."}
}

var setupHealthCmd = &cobra.Command{
	Use:   "health",
	Short: "Is my tracking working: latest click, postback, cron, domain",
	Long: "Reads what this account's records say about its tracking. Nothing is requested or written.\n" +
		"`status` is working, attention (something is late or refused), broken (the last\n" +
		"`p202 setup check` failed) or not_checked (nothing has shown yet that conversions are\n" +
		"recorded). Each check is ok, waiting, warning or failed.",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get(trackingCheckEndpoint, nil)
		if err != nil {
			return hintTrackingCheckError(c, err)
		}
		if setupMachineOutput() || quietOutput {
			return render(data)
		}
		var health struct {
			Data struct {
				Status  string              `json:"status"`
				Summary string              `json:"summary"`
				Checks  []trackingCheckStep `json:"checks"`
			} `json:"data"`
		}
		if err := json.Unmarshal(data, &health); err != nil || health.Data.Status == "" {
			return trackingAnswerError(err)
		}
		fmt.Printf("%s: %s\n", health.Data.Status, health.Data.Summary)
		printTrackingSteps(health.Data.Checks)
		return nil
	},
}

var setupTrackingCheckCmd = &cobra.Command{
	Use:   "check",
	Short: "Run a test click and postback and read them back",
	Long: "The server clicks a test tracking link on its own tracking domain, reads the SubID from the\n" +
		"redirect, fires its postback URL with that SubID and your postback credentials, and looks for\n" +
		"the click and the conversion in the database. Each step says passed, failed or skipped.\n\n" +
		"The records belong to a test account that no report, export or destination reads. Nothing is\n" +
		"sent to an ad platform, a webhook or a network, and the test offer is never opened.\n" +
		"The command exits 0 whatever was found: read `status` and `failed_step` under --json.\n" +
		"With --url the conversion is reported through the postback or pixel URL you gave a network,\n" +
		"filled in as the network would (its macros replaced, its token as pasted). The URL's own\n" +
		"host is not opened: the request goes to this install, and `url.notes` says when they differ.\n\n" +
		"An account may run 6 checks a minute, and an install runs one at a time. To follow one of\n" +
		"your own trackers instead, with a conversion your reports do count, use\n" +
		"`p202 conversion simulate`.",
	Example: "  p202 setup check\n" +
		"  p202 setup check --url 'https://track.example.com/tracking202/static/gpb.php?amount={payout}&subid={aff_sub}'\n" +
		"  p202 setup check --json",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		if api.StagedMode() {
			return validationError("--staged cannot apply to `setup check`: its click and conversion are recorded at once").
				WithHint("Run it without --staged.")
		}
		body := map[string]interface{}{}
		if cmd.Flags().Changed("url") {
			pasted, _ := cmd.Flags().GetString("url")
			body["url"] = pasted
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Post(trackingCheckEndpoint, body)
		if err != nil {
			return hintTrackingCheckError(c, err)
		}
		if setupMachineOutput() || quietOutput {
			return render(data)
		}
		var check struct {
			Data struct {
				Status        string              `json:"status"`
				Steps         []trackingCheckStep `json:"steps"`
				Domain        string              `json:"domain"`
				DomainProblem *string             `json:"domain_problem"`
				Evidence      struct {
					ClickID      *int64       `json:"click_id"`
					ConversionID *int64       `json:"conversion_id"`
					Amount       *json.Number `json:"conversion_amount"`
					Currency     *string      `json:"conversion_currency"`
				} `json:"evidence"`
				URL *struct {
					Endpoint string   `json:"endpoint"`
					Notes    []string `json:"notes"`
				} `json:"url"`
			} `json:"data"`
		}
		if err := json.Unmarshal(data, &check); err != nil || check.Data.Status == "" {
			return trackingAnswerError(err)
		}
		fmt.Printf("Tracking check: %s\n", check.Data.Status)
		printTrackingSteps(check.Data.Steps)
		if e := check.Data.Evidence; e.ConversionID != nil && e.ClickID != nil && e.Amount != nil {
			currency := ""
			if e.Currency != nil {
				currency = " " + *e.Currency
			}
			fmt.Printf("Recorded: conversion %d on click %d, %s%s\n", *e.ConversionID, *e.ClickID, *e.Amount, currency)
		}
		if check.Data.URL != nil {
			for _, note := range check.Data.URL.Notes {
				fmt.Printf("Note: %s\n", note)
			}
		}
		if check.Data.DomainProblem != nil {
			fmt.Printf("This server could not reach its own tracking domain %s, so it checked itself directly: %s\n",
				check.Data.Domain, *check.Data.DomainProblem)
		}
		return nil
	},
}

// The checklist on Home, "Get started" (/setup/progress).
var setupProgressCmd = &cobra.Command{
	Use:   "progress",
	Short: "First-run steps, and the next one",
	Long: "Reads the five first-run steps: traffic source, campaign, tracking link, first click and first\n" +
		"sale (a test one counts). `next` is the first step left, `complete` says none is, and\n" +
		"`activated` says a real sale has been recorded. Under --json the link step carries `url`,\n" +
		"the link to put in the ad. Nothing is written.",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("setup/progress", nil)
		if err != nil {
			var apiErr *api.APIError
			if errors.As(err, &apiErr) && apiErr.Status == 404 && !c.SupportsCapability("features", "setup_progress") && c.CapabilitiesError() == nil {
				return withHint(err, "This server has no setup progress (capabilities features.setup_progress): upgrade Prosper202, or look with `p202 campaign list` and `p202 tracker list`.")
			}
			if errors.As(err, &apiErr) && apiErr.Status == 403 && strings.Contains(apiErr.Message, "scope") {
				return withHint(err, "The key needs setup, ppc-accounts, campaigns, trackers, clicks and conversions with :read.")
			}
			return setupRequestError(c, err, "Home > Get started")
		}
		if setupMachineOutput() || quietOutput {
			return render(data)
		}
		var progress struct {
			Data struct {
				Done  int     `json:"done"`
				Total int     `json:"total"`
				Next  *string `json:"next"`
				Steps []struct {
					ID   string  `json:"id"`
					Done bool    `json:"done"`
					From *string `json:"from"`
					URL  *string `json:"url"`
				} `json:"steps"`
			} `json:"data"`
		}
		if err := json.Unmarshal(data, &progress); err != nil || len(progress.Data.Steps) == 0 {
			return &CLIError{Category: "server", ExitCode: ExitServer,
				Message: fmt.Sprintf("the server's answer is not setup progress (%v)", err),
				Hint:    "Check the server with `p202 system health`; rerun with --json to see what it sent."}
		}
		fmt.Printf("%d of %d steps done\n", progress.Data.Done, progress.Data.Total)
		for _, s := range progress.Data.Steps {
			mark, more := "to do", ""
			if s.Done {
				mark = "done"
				if s.From != nil {
					more = " (" + *s.From + ")"
				}
			}
			fmt.Printf("%-6s %s%s\n", mark, s.ID, more)
			if s.URL != nil {
				fmt.Printf("       %s\n", *s.URL)
			}
		}
		if progress.Data.Next != nil {
			fmt.Printf("Next: %s\n", setupNextCommand(*progress.Data.Next))
		}
		return nil
	},
}

// setupNextCommand is the command that does a step.
func setupNextCommand(step string) string {
	switch step {
	case "traffic_source":
		return "p202 ppc-network create, then p202 ppc-account create"
	case "campaign":
		return "p202 aff-network create, then p202 campaign create"
	case "link":
		return "p202 tracker create-with-url"
	case "click":
		return "open the link once, or wait for a visitor"
	case "conversion":
		return "p202 setup check --url '<your network's postback URL>'"
	}
	return step
}

func init() {
	setupTrackingCheckCmd.Flags().String("url", "", "Test the postback or pixel URL you gave a network")
	setupCmd.AddCommand(setupProgressCmd, setupHealthCmd, setupTrackingCheckCmd)
	rootCmd.AddCommand(setupCmd)
}
