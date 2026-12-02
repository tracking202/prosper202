package cmd

import (
	"io"
	"os"

	"github.com/spf13/cobra"

	"p202/internal/api"
)

// destinationPayloadMaxBytes is PayloadCheck::MAX_BYTES on the server: one request body.
const destinationPayloadMaxBytes = 1 << 20

var destinationCheckPayloadCmd = &cobra.Command{
	Use:   "check-payload",
	Short: "Check a conversions API payload for what Meta, TikTok, Google or LinkedIn would refuse (sends nothing to them)",
	Long: "Reads the request body you send an ad platform's conversions API (Meta's Conversions API, TikTok's Events\n" +
		"API, Google's Data Manager or Ads conversion upload, LinkedIn's Conversions API) and answers what the\n" +
		"platform would reject and what would cost matches: an unhashed email, a hash of the wrong clean-up, a time\n" +
		"in the future or too old, a missing event id. A curl command wrapping the body is read too. The install\n" +
		"checks it and nothing is sent to the platform or stored. Prosper202's own destinations check every event\n" +
		"this way before it goes.\n\n" +
		"verdict is ok, warnings, rejected or unreadable; findings name each field (data.0.event_time).\n\n" +
		"Examples:\n" +
		"  p202 destination check-payload --file body.json\n" +
		"  pbpaste | p202 destination check-payload --file -\n" +
		"  p202 destination check-payload --payload '{\"data\":[{\"event_name\":\"Purchase\", ...}]}'",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		text, _ := cmd.Flags().GetString("payload")
		file, _ := cmd.Flags().GetString("file")
		given := cmd.Flags().Changed("payload")
		if given == cmd.Flags().Changed("file") {
			return validationError("give the payload with --file (a path, or - for piped stdin) or --payload, and only one of them").
				WithHint("`p202 destination check-payload --file body.json`, or pipe it in with `--file -`, or pass the JSON with --payload.")
		}
		if !given {
			raw, err := readPayloadFile(file)
			if err != nil {
				return err
			}
			text = raw
		}
		if text == "" {
			return validationError("the payload is empty").WithHint("Pass the request body you send the platform: its JSON, or the curl command that sends it.")
		}
		if len(text) > destinationPayloadMaxBytes {
			return validationError("the payload is %d bytes; at most %d are read", len(text), destinationPayloadMaxBytes).
				WithHint("Check one request body at a time.")
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Post("destinations/payload-check", map[string]interface{}{"payload": text})
		if err != nil {
			return err
		}
		return render(data)
	},
}

// readPayloadFile reads a payload file, or piped stdin for "-", refusing more than one request body.
func readPayloadFile(file string) (string, error) {
	var raw []byte
	var err error
	if file == "-" {
		if isTerminal(os.Stdin) {
			return "", validationError("- reads piped stdin, and nothing is piped").
				WithHint("Pipe the payload in (`cat body.json | p202 destination check-payload --file -`) or pass a file path.")
		}
		raw, err = io.ReadAll(io.LimitReader(os.Stdin, destinationPayloadMaxBytes+1))
	} else {
		var f *os.File
		f, err = os.Open(file)
		if err == nil {
			raw, err = io.ReadAll(io.LimitReader(f, destinationPayloadMaxBytes+1))
			_ = f.Close()
		}
	}
	if err != nil {
		return "", validationError("reading the payload: %v", err).WithHint("Pass the path of a file holding the request body, or - for piped stdin.")
	}
	if len(raw) > destinationPayloadMaxBytes {
		return "", validationError("the payload is more than %d bytes", destinationPayloadMaxBytes).WithHint("Check one request body at a time.")
	}
	return string(raw), nil
}

var destinationHashMatchCmd = &cobra.Command{
	Use:   "hash-match",
	Short: "Which platform's clean-up of an email or phone number gives a SHA-256 hash (nothing stored or sent)",
	Long: "Cleans up an email address or phone number the way each ad platform asks before hashing (Meta, TikTok\n" +
		"and LinkedIn lowercase an email; Google also drops a Gmail address's dots and +tag; Google and TikTok\n" +
		"hash a phone with its +, Meta and LinkedIn without) and compares each SHA-256 with --hash. Without\n" +
		"--hash it lists each platform's version and its hash. The install answers; nothing is stored or sent.\n\n" +
		"verdict is match (matched names the clean-up), no_cleanup (the hash is of the value as typed: clean it up\n" +
		"first), no_match, not_a_hash, unreadable or listed.\n\n" +
		"Examples:\n" +
		"  p202 destination hash-match --value ' Jo.Smith+ads@Gmail.com ' --hash 5e88…\n" +
		"  p202 destination hash-match --value '(415) 555-0100' --calling-code 1\n" +
		"  printf %s \"$EMAIL\" | p202 destination hash-match --value-file -",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		value, _ := cmd.Flags().GetString("value")
		if cmd.Flags().Changed("value") == cmd.Flags().Changed("value-file") {
			return validationError("give the email address or phone number with --value or --value-file, and only one of them").
				WithHint("--value-file reads it from a file, or - for piped stdin, so it stays out of your shell history.")
		}
		if file, _ := cmd.Flags().GetString("value-file"); cmd.Flags().Changed("value-file") {
			v, err := readSecretFile(file, "value-file", "value", "Put the email address or phone number in it.")
			if err != nil {
				return err
			}
			value = v
		}
		body := map[string]interface{}{"value": value}
		if cmd.Flags().Changed("hash") {
			h, _ := cmd.Flags().GetString("hash")
			body["hash"] = h
		}
		if cmd.Flags().Changed("calling-code") {
			cc, _ := cmd.Flags().GetString("calling-code")
			body["calling_code"] = cc
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Post("destinations/hash-match", body)
		if err != nil {
			return err
		}
		return render(data)
	},
}

func init() {
	destinationCheckPayloadCmd.Flags().String("file", "", "File holding the request body; - reads piped stdin")
	destinationCheckPayloadCmd.Flags().String("payload", "", "The request body as text, in place of --file")
	destinationHashMatchCmd.Flags().String("value", "", "The email address or phone number, as you have it")
	destinationHashMatchCmd.Flags().String("value-file", "", "File holding the email address or phone number, in place of --value; - reads piped stdin")
	destinationHashMatchCmd.Flags().String("hash", "", "The SHA-256 hash to compare (64 hex characters); leave it out to list each platform's version")
	destinationHashMatchCmd.Flags().String("calling-code", "", "The calling code for a phone number written without one (1, 44)")
	destinationCmd.AddCommand(destinationCheckPayloadCmd, destinationHashMatchCmd)
}
