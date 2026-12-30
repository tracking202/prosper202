package cmd

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"net"
	"net/http"
	"net/netip"
	"strings"
	"time"

	"p202/internal/api"
	"p202/internal/extensioncheck"
	"p202/internal/output"

	"github.com/spf13/cobra"
)

// extensionCheckNet is the network the checks use; tests replace it.
var extensionCheckNet = func(o *extensioncheck.Options) {
	o.Client = &http.Client{CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }}
	o.Now = time.Now
	o.Lookup = func(ctx context.Context, host string) ([]netip.Addr, error) {
		return net.DefaultResolver.LookupNetIP(ctx, "ip", host)
	}
}

var extensionTestCmd = &cobra.Command{
	Use:   "test <manifest>",
	Short: "For publishers: test an extension's service the way Prosper202 uses it",
	Long: "Sends the service made-up events and reads its pages, from its manifest alone: does it answer, take every\n" +
		"event it asked for, refuse what is not signed, was changed or is old, and may its pages be shown? Give\n" +
		"it a copy of the service that may hold made-up records, with a signing secret of its own:\n\n" +
		"  printf 'whsec_%s' \"$(openssl rand -base64 32)\" > test-secret      # start the service with it\n" +
		"  p202 extension test manifest.json --signing-secret-file test-secret --service-url http://127.0.0.1:8808\n\n" +
		"--with-hooks also sends the migrate and uninstall messages, which can delete the copy's records.\n" +
		"The result is passed when every check was asked and passed, incomplete when something was not asked.\n" +
		"Asks no install; `p202 extension validate` asks yours whether it can run the manifest.",
	Args: cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		if api.StagedMode() {
			return validationError("--staged cannot apply to `extension test`: it changes nothing here").WithHint("Run it without --staged.")
		}
		text, id, err := extensionManifest(args[0])
		if err != nil {
			return err
		}
		if _, err := extensionID(id); err != nil {
			return err
		}
		var o extensioncheck.Options
		if err := json.Unmarshal([]byte(text), &o.Manifest); err != nil {
			return validationError("%s is not a manifest: %v", args[0], err).
				WithHint("`p202 extension validate %s` names every field that is wrong.", args[0])
		}
		for flag, into := range map[string]*string{"service-url": &o.Service, "install-url": &o.Install} {
			if !cmd.Flags().Changed(flag) {
				continue
			}
			value, _ := cmd.Flags().GetString(flag)
			if *into, err = extensioncheck.Origin(strings.TrimSpace(value), true); err != nil {
				return validationError("--%s %s %v", flag, value, err).
					WithHint("Give the scheme, the host and any port, with no path; http is taken for this computer alone (http://127.0.0.1:8808).")
			}
		}
		if cmd.Flags().Changed("signing-secret-file") {
			file, _ := cmd.Flags().GetString("signing-secret-file")
			secret, err := readSecretFile(file, "signing-secret-file", "signing secret", "It holds the whsec_ secret the service was started with.")
			if err != nil {
				return err
			}
			if o.Key, err = extensioncheck.SigningKey(secret); err != nil {
				return validationError("--signing-secret-file: %v", err).
					WithHint("Use the one `p202 extension activate` printed, or a new one: whsec_ followed by `openssl rand -base64 32`.")
			}
		}
		o.Hooks, _ = cmd.Flags().GetBool("with-hooks")
		if o.Hooks && o.Key == nil {
			return validationError("--with-hooks needs --signing-secret-file").
				WithHint("The migrate and uninstall messages are only taken when they are signed.")
		}
		extensionCheckNet(&o)
		checks, err := extensioncheck.Run(cmd.Context(), o)
		if errors.Is(err, context.Canceled) {
			return err
		}
		if err != nil {
			return validationError("%s: %v", args[0], err).WithHint("`p202 extension validate %s` names every field that is wrong.", args[0])
		}
		return renderExtensionChecks(o.Manifest, text, checks)
	},
}

func renderExtensionChecks(m extensioncheck.Manifest, text string, checks []extensioncheck.Check) error {
	count := map[string]int{}
	rows := []map[string]interface{}{}
	for _, c := range checks {
		count[c.Result]++
		rows = append(rows, map[string]interface{}{"check": c.Check, "result": c.Result, "detail": c.Detail})
	}
	verdict := extensioncheck.Verdict(checks)
	if jsonOutput || ndjsonOutput {
		sum := sha256.Sum256([]byte(text))
		if err := renderLocal(map[string]interface{}{
			"id": m.ID, "version": m.Version, "manifest_sha256": hex.EncodeToString(sum[:]), "extension_api": "1.0", "result": verdict,
			"passed": count[extensioncheck.Passed], "failed": count[extensioncheck.Failed], "skipped": count[extensioncheck.Skipped], "checks": rows,
		}); err != nil {
			return err
		}
	} else if err := renderRows(rows); err != nil {
		return err
	}
	if n := count[extensioncheck.Failed]; n > 0 {
		return partialFailureError("%s %s did not pass: %d of %d checks failed", m.ID, m.Version, n, len(checks)).
			WithHint("Each failed row says what the service did. documentation/features/extensions.md says what it is sent and has a service that passes.")
	}
	output.Success("%s %s: %s. %d passed, %d not asked.", m.ID, m.Version, verdict, count[extensioncheck.Passed], count[extensioncheck.Skipped])
	return nil
}

func init() {
	extensionTestCmd.Flags().String("signing-secret-file", "", "File holding the signing secret (whsec_...) the service was started with; - reads piped stdin")
	extensionTestCmd.Flags().String("service-url", "", "Test the service here instead of at the manifest's base_url, such as http://127.0.0.1:8808")
	extensionTestCmd.Flags().String("install-url", "", "Also ask whether the pages may be shown in this Prosper202, such as https://track.example.com")
	extensionTestCmd.Flags().Bool("with-hooks", false, "Also send signed migrate and uninstall messages: the service may change or delete its records")
	extensionCmd.AddCommand(extensionTestCmd)
}
