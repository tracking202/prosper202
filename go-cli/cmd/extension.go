package cmd

import (
	"crypto/ed25519"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"regexp"
	"strconv"
	"strings"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

// Extensions (/extensions on the server, My Account › Extensions): services
// of other publishers installed on the account from a manifest. keygen and
// sign are the publisher's half and send nothing.

const (
	extensionEndpoint = "extensions"
	// extensionManifestMax is Prosper202\Extension\Manifest::MAX_BYTES.
	extensionManifestMax = 65536
)

var extensionIDPattern = regexp.MustCompile(`^[a-z][a-z0-9-]*(\.[a-z0-9][a-z0-9-]*){1,7}$`)

// extensionSignature is the file `extension sign` writes beside a manifest.
type extensionSignature struct {
	Signature string `json:"signature"`
	PublicKey string `json:"public_key"`
}

var extensionCmd = &cobra.Command{
	Use:     "extension",
	Aliases: []string{"extensions"},
	Short:   "Extensions: install, run and remove other publishers' services on the account",
	Long: "An extension is a service on its publisher's own servers. It gets an API key holding only the\n" +
		"permissions you grant, the events they allow, and pages in fixed places. None of its code runs in\n" +
		"Prosper202. Needs an administrator's key.\n\n" +
		"  p202 extension validate manifest.json                # what it asks for; installs nothing\n" +
		"  p202 extension install manifest.json --grant reports:read,conversions:read --trust-publisher-key ed25519:...\n" +
		"  p202 extension settings com.example.analytics --set region=eu --set-file token=./token.txt\n" +
		"  p202 extension activate com.example.analytics        # shows its API key and signing secret once\n" +
		"  p202 extension upgrade manifest-2.json\n" +
		"  p202 extension uninstall com.example.analytics --dry-run",
}

func extensionID(arg string) (string, error) {
	id := strings.TrimSpace(arg)
	if len(id) > 80 || !extensionIDPattern.MatchString(id) {
		return "", validationError("%q is not an extension's id: a reverse-DNS name in lower case, such as com.example.analytics", arg).
			WithHint("`p202 extension list` shows the ids of the extensions installed.")
	}
	return id, nil
}

// extensionManifest reads a manifest's exact text, and the id in it.
func extensionManifest(path string) (string, string, error) {
	info, err := os.Stat(path)
	if err != nil {
		return "", "", validationError("reading the manifest: %v", err).WithHint("Pass the path of the .json file the extension's publisher gave you.")
	}
	if info.IsDir() || info.Size() > extensionManifestMax {
		return "", "", validationError("%s is not a manifest: it must be a file of at most %d bytes", path, extensionManifestMax).
			WithHint("Pass the path of the .json file the extension's publisher gave you.")
	}
	raw, err := os.ReadFile(path)
	if err != nil {
		return "", "", validationError("reading the manifest: %v", err).WithHint("Pass the path of the .json file the extension's publisher gave you.")
	}
	var named struct {
		ID string `json:"id"`
	}
	if err := json.Unmarshal(raw, &named); err != nil {
		return "", "", validationError("%s is not a JSON manifest: %v", path, err).
			WithHint("documentation/features/extensions.md describes a manifest, and schemas/extension-manifest.v1.schema.json checks one in an editor.")
	}
	return string(raw), named.ID, nil
}

// extensionPackage is the body of a manifest and its signature: --signature-file, or <manifest>.sig when there is one.
func extensionPackage(cmd *cobra.Command, path string) (map[string]interface{}, string, error) {
	manifest, id, err := extensionManifest(path)
	if err != nil {
		return nil, "", err
	}
	body := map[string]interface{}{"manifest": manifest}
	sigPath, _ := cmd.Flags().GetString("signature-file")
	asked := cmd.Flags().Changed("signature-file")
	if !asked {
		sigPath = path + ".sig"
	}
	raw, err := os.ReadFile(sigPath)
	if err != nil {
		if !asked && errors.Is(err, fs.ErrNotExist) {
			return body, id, nil
		}
		return nil, "", validationError("reading the signature: %v", err).WithHint("Pass --signature-file the .sig file `p202 extension sign` wrote.")
	}
	var sig extensionSignature
	if err := json.Unmarshal(raw, &sig); err != nil || sig.Signature == "" || sig.PublicKey == "" {
		return nil, "", validationError("%s is not a signature file: it holds signature and public_key as JSON", sigPath).
			WithHint("The publisher makes it with `p202 extension sign manifest.json --key-file <key>`.")
	}
	body["signature"], body["public_key"] = sig.Signature, sig.PublicKey
	return body, id, nil
}

// extensionInstallBody adds install's and upgrade's decisions to the package.
func extensionInstallBody(cmd *cobra.Command, path string) (map[string]interface{}, string, error) {
	body, id, err := extensionPackage(cmd, path)
	if err != nil {
		return nil, "", err
	}
	if cmd.Flags().Changed("grant") {
		list, _ := cmd.Flags().GetString("grant")
		grant := []string{}
		for _, scope := range strings.Split(list, ",") {
			scope = strings.TrimSpace(scope)
			if scope == "" {
				return nil, "", validationError("--grant holds an empty permission: %q", list).
					WithHint("List them with commas, as --grant reports:read,conversions:read; `p202 extension validate %s` shows the ones it asks for.", path)
			}
			grant = append(grant, scope)
		}
		body["grant"] = grant
	}
	if ack, _ := cmd.Flags().GetBool("acknowledge-unsigned"); ack {
		body["acknowledge_unsigned"] = true
	}
	if cmd.Flags().Changed("trust-publisher-key") {
		v, _ := cmd.Flags().GetString("trust-publisher-key")
		body["trust_publisher_key"] = strings.TrimSpace(v)
	}
	return body, id, nil
}

func hintExtensionError(err error) error {
	var apiErr *api.APIError
	if !errors.As(err, &apiErr) {
		return err
	}
	switch refusalStatus(apiErr) {
	case 404:
		return withHint(err, "`p202 extension list` shows the extensions installed on this account.")
	case 409:
		return withHint(err, "`p202 extension get <id>` shows its status, what it still needs and the version it can go back to.")
	case 503:
		return withHint(err, "Nothing was changed. Ask the extension's service with `p202 extension health-check <id>` and try again; an uninstall can go ahead without it with --ignore-service.")
	case 422:
		if _, ok := apiErr.FieldErrors["acknowledge_unsigned"]; ok {
			return withHint(err, "Nothing shows who published an unsigned manifest. If its owner accepts that, run it again with --acknowledge-unsigned.")
		}
		if _, ok := apiErr.FieldErrors["trust_publisher_key"]; ok {
			return withHint(err, "Compare the fingerprint with the one the publisher gives as theirs, then pass it as --trust-publisher-key.")
		}
		for field := range apiErr.FieldErrors {
			if field == "grant" || strings.HasPrefix(field, "grant.") {
				return withHint(err, "Pass --grant with permissions the manifest asks for and your key holds; `p202 extension validate <manifest>` lists both.")
			}
			if strings.HasPrefix(field, "settings") {
				return withHint(err, "`p202 extension get <id>` shows each setting's kind and choices (manifest.settings).")
			}
		}
		return withHint(err, "`p202 extension validate <manifest>` checks a manifest without installing it.")
	}
	return err
}

// extensionNotStaged refuses --staged where the server would: a proposal may
// hold neither the credentials an answer carries nor a secret setting.
func extensionNotStaged(name string) error {
	if api.StagedMode() {
		return validationError("--staged cannot apply to `extension %s`: the route is not stageable", name).WithHint("Run it without --staged.")
	}
	return nil
}

func extensionSend(call func(*api.Client) ([]byte, error)) error {
	c, err := api.NewFromConfig()
	if err != nil {
		return err
	}
	data, err := call(c)
	if err != nil {
		return hintExtensionError(err)
	}
	return render(data)
}

// extensionConfirm asks unless --force or --staged was given; false means the person said no.
func extensionConfirm(cmd *cobra.Command, question, id string) (bool, error) {
	if force, _ := cmd.Flags().GetBool("force"); force || api.StagedMode() {
		return true, nil
	}
	ok, err := confirmAction(cmd, question, id)
	if err == nil && !ok {
		fmt.Fprintln(os.Stderr, "Cancelled.")
	}
	return ok, err
}

var extensionListCmd = &cobra.Command{
	Use:   "list",
	Short: "Extensions installed on the account",
	Args:  cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get(extensionEndpoint, nil)
		if err != nil {
			return hintExtensionError(err)
		}
		return renderWithColumns(data, []string{"id", "version", "status", "signed", "granted"}, nil)
	},
}

var extensionGetCmd = &cobra.Command{
	Use:   "get <id>",
	Short: "One extension: its grant, settings, health, versions and log",
	Args:  cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		id, err := extensionID(args[0])
		if err != nil {
			return err
		}
		return extensionSend(func(c *api.Client) ([]byte, error) { return c.Get(extensionEndpoint+"/"+id, nil) })
	},
}

var extensionValidateCmd = &cobra.Command{
	Use:   "validate <manifest>",
	Short: "Check a manifest and show what it asks for, without installing it",
	Long:  "Asks the install to read the manifest, and its .sig file when there is one: whether it is signed, whether this version can run it, and which permissions you could not grant.",
	Args:  cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		if api.StagedMode() {
			return validationError("--staged cannot apply to `extension validate`: it changes nothing").WithHint("Run it without --staged.")
		}
		body, _, err := extensionPackage(cmd, args[0])
		if err != nil {
			return err
		}
		return extensionSend(func(c *api.Client) ([]byte, error) { return c.PostUpdate(extensionEndpoint+"/validate", nil, body) })
	},
}

var extensionInstallCmd = &cobra.Command{
	Use:   "install <manifest>",
	Short: "Install an extension from its manifest",
	Long: "Stores the manifest and what you grant. The extension is given nothing until `extension activate`.\n" +
		"A signature that does not verify is always refused. A signed manifest needs --trust-publisher-key;\n" +
		"one with no signature needs --acknowledge-unsigned and stays marked unsigned.",
	Args: cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		body, _, err := extensionInstallBody(cmd, args[0])
		if err != nil {
			return err
		}
		return extensionSend(func(c *api.Client) ([]byte, error) { return c.Post(extensionEndpoint, body) })
	},
}

var extensionUpgradeCmd = &cobra.Command{
	Use:   "upgrade <manifest>",
	Short: "Install a newer version of an extension",
	Long: "The manifest's id names the extension. Its service migrates its own records first, and one that does\n" +
		"not finish leaves the extension as it was. A version that asks for a new permission needs --grant,\n" +
		"the whole list it is to hold.",
	Args: cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		body, named, err := extensionInstallBody(cmd, args[0])
		if err != nil {
			return err
		}
		id, err := extensionID(named)
		if err != nil {
			return err
		}
		return extensionSend(func(c *api.Client) ([]byte, error) {
			return c.PostUpdate(extensionEndpoint+"/"+id+"/upgrade", nil, body)
		})
	},
}

// extensionAct is one act on an installed extension: POST with an empty body.
func extensionAct(use, path, short, long, question string, stageable bool) *cobra.Command {
	cmd := &cobra.Command{
		Use:   use + " <id>",
		Short: short,
		Long:  long,
		Args:  cobra.ExactArgs(1),
		RunE: func(cmd *cobra.Command, args []string) error {
			id, err := extensionID(args[0])
			if err != nil {
				return err
			}
			if !stageable {
				if err := extensionNotStaged(use); err != nil {
					return err
				}
			}
			if question != "" {
				if ok, err := extensionConfirm(cmd, question, id); err != nil || !ok {
					return err
				}
			}
			return extensionSend(func(c *api.Client) ([]byte, error) {
				return c.PostUpdate(extensionEndpoint+"/"+id+"/"+path, nil, map[string]interface{}{})
			})
		},
	}
	if question != "" {
		cmd.Flags().BoolP("force", "f", false, "Skip the confirmation prompt")
	}
	return cmd
}

var extensionUninstallCmd = &cobra.Command{
	Use:   "uninstall <id>",
	Short: "Remove an extension, its credentials, settings and secrets",
	Long: "Tells its service first; one that does not confirm stops the uninstall unless --ignore-service.\n" +
		"The records the service keeps are its publisher's to delete or keep, as the manifest declares;\n" +
		"the answer's service_records says which.",
	Args: cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		id, err := extensionID(args[0])
		if err != nil {
			return err
		}
		path := extensionEndpoint + "/" + id
		if dry, _ := cmd.Flags().GetBool("dry-run"); dry {
			return extensionSend(func(c *api.Client) ([]byte, error) { return c.DeletePreview(path) })
		}
		if ok, err := extensionConfirm(cmd, "Uninstall %s and remove its credentials, settings and secrets?", id); err != nil || !ok {
			return err
		}
		body := map[string]interface{}{}
		if ignore, _ := cmd.Flags().GetBool("ignore-service"); ignore {
			body["force"] = true
		}
		return extensionSend(func(c *api.Client) ([]byte, error) { return c.DeleteWithBody(path, body) })
	},
}

// extensionSettingValue reads a value as the manifest's kind has it.
func extensionSettingValue(kind, name, text string) (interface{}, error) {
	switch kind {
	case "integer":
		n, err := strconv.ParseInt(text, 10, 64)
		if err != nil {
			return nil, validationError("--set %s=%s: %s is a whole number", name, text, name).
				WithHint("`p202 extension get <id>` shows each setting's kind and choices (manifest.settings).")
		}
		return n, nil
	case "boolean":
		if text != "true" && text != "false" {
			return nil, validationError("--set %s=%s: %s is true or false", name, text, name).
				WithHint("`p202 extension get <id>` shows each setting's kind and choices (manifest.settings).")
		}
		return text == "true", nil
	}
	return text, nil
}

var extensionSettingsCmd = &cobra.Command{
	Use:   "settings <id>",
	Short: "Set an extension's settings and secrets",
	Long: "Changes the settings named and leaves the others. A secret is read from a file (- for piped stdin),\n" +
		"kept in the install's secrets vault and never shown.\n\n" +
		"  p202 extension settings com.example.analytics --set region=eu --set-file token=./token.txt\n" +
		"  p202 extension settings com.example.analytics --clear region",
	Args: cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		id, err := extensionID(args[0])
		if err != nil {
			return err
		}
		if err := extensionNotStaged("settings"); err != nil {
			return err
		}
		set, _ := cmd.Flags().GetStringArray("set")
		files, _ := cmd.Flags().GetStringArray("set-file")
		clear, _ := cmd.Flags().GetStringArray("clear")
		settings := map[string]interface{}{}
		put := func(flag, name string, value interface{}) error {
			if name == "" {
				return validationError("--%s needs a setting's name", flag).WithHint("Write it as --set name=value, --set-file name=path or --clear name.")
			}
			if _, twice := settings[name]; twice {
				return validationError("%s is given twice", name).WithHint("Give each setting once, with --set, --set-file or --clear.")
			}
			settings[name] = value
			return nil
		}
		for _, pair := range set {
			name, value, ok := strings.Cut(pair, "=")
			if !ok {
				return validationError("--set must be name=value, got %q", pair).WithHint("For a secret use --set-file name=path; to remove a value use --clear name.")
			}
			if err := put("set", name, value); err != nil {
				return err
			}
		}
		fromFile := map[string]bool{}
		for _, pair := range files {
			name, path, ok := strings.Cut(pair, "=")
			if !ok || path == "" {
				return validationError("--set-file must be name=path, got %q", pair).WithHint("The file holds only the value; - reads piped stdin.")
			}
			value, err := readSecretFile(path, "set-file", name, "The file holds only the setting's value.")
			if err != nil {
				return err
			}
			if err := put("set-file", name, value); err != nil {
				return err
			}
			fromFile[name] = true
		}
		for _, name := range clear {
			if err := put("clear", name, nil); err != nil {
				return err
			}
		}
		if len(settings) == 0 {
			return validationError("nothing to change").WithHint("Pass --set name=value, --set-file name=path or --clear name; `p202 extension get %s` shows its settings.", id)
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		if len(set) > 0 {
			current, err := c.Get(extensionEndpoint+"/"+id, nil)
			if err != nil {
				return hintExtensionError(err)
			}
			var view struct {
				Data struct {
					Manifest struct {
						Settings []struct {
							Name string `json:"name"`
							Kind string `json:"kind"`
						} `json:"settings"`
					} `json:"manifest"`
				} `json:"data"`
			}
			if err := json.Unmarshal(current, &view); err != nil {
				return fmt.Errorf("reading the extension's settings: %w", err)
			}
			for _, s := range view.Data.Manifest.Settings {
				text, given := settings[s.Name].(string)
				if !given || fromFile[s.Name] {
					continue
				}
				if s.Kind == "secret" {
					return validationError("%s is a secret: on a command line it would stay in the shell's history", s.Name).
						WithHint("Pass it as --set-file %s=<path>, or --set-file %s=- with the value piped in.", s.Name, s.Name)
				}
				if settings[s.Name], err = extensionSettingValue(s.Kind, s.Name, text); err != nil {
					return err
				}
			}
		}
		data, err := c.Put(extensionEndpoint+"/"+id+"/settings", map[string]interface{}{"settings": settings})
		if err != nil {
			return hintExtensionError(err)
		}
		return render(data)
	},
}

func extensionFingerprint(key ed25519.PublicKey) string {
	sum := sha256.Sum256(key)
	return "ed25519:" + hex.EncodeToString(sum[:])
}

// extensionWriteNew writes a file that must not be there yet: a signing key is never written over.
func extensionWriteNew(path string, data []byte, mode os.FileMode) error {
	f, err := os.OpenFile(path, os.O_WRONLY|os.O_CREATE|os.O_EXCL, mode)
	if errors.Is(err, fs.ErrExist) {
		return validationError("%s already exists", path).WithHint("Nothing was written. Pick another path, or move the file away first.")
	}
	if err != nil {
		return validationError("creating %s: %v", path, err).WithHint("Pass a path in a directory you can write to.")
	}
	if _, err := f.Write(data); err != nil {
		_ = f.Close()
		return fmt.Errorf("writing %s: %w", path, err)
	}
	if err := f.Close(); err != nil {
		return fmt.Errorf("writing %s: %w", path, err)
	}
	return nil
}

func renderLocal(value map[string]interface{}) error {
	data, err := json.Marshal(map[string]interface{}{"data": value})
	if err != nil {
		return fmt.Errorf("encoding the answer: %w", err)
	}
	return render(data)
}

var extensionKeygenCmd = &cobra.Command{
	Use:   "keygen",
	Short: "For publishers: make a key to sign manifests with",
	Long: "Writes a new Ed25519 private key to --key-file, readable by you alone, and prints the public key and\n" +
		"its fingerprint. Publish the fingerprint where people can compare it. Keep the private key: installs\n" +
		"take later versions only from the key they trusted first. Sends nothing.",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		path, _ := cmd.Flags().GetString("key-file")
		if strings.TrimSpace(path) == "" {
			return validationError("--key-file is required: where to write the private key").WithHint("For example --key-file ./extension-signing.key; keep it out of version control.")
		}
		public, private, err := ed25519.GenerateKey(nil)
		if err != nil {
			return fmt.Errorf("making a key: %w", err)
		}
		if err := extensionWriteNew(path, []byte(base64.StdEncoding.EncodeToString(private.Seed())+"\n"), 0o600); err != nil {
			return err
		}
		return renderLocal(map[string]interface{}{
			"key_file": path, "public_key": base64.StdEncoding.EncodeToString(public), "fingerprint": extensionFingerprint(public),
		})
	},
}

var extensionSignCmd = &cobra.Command{
	Use:   "sign <manifest>",
	Short: "For publishers: sign a manifest",
	Long: "Writes <manifest>.sig, which goes with the manifest: `extension install` and `extension upgrade` find it\n" +
		"beside it. The signature is over the file's exact bytes, so sign last. Sends nothing.",
	Args: cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		keyFile, _ := cmd.Flags().GetString("key-file")
		if strings.TrimSpace(keyFile) == "" {
			return validationError("--key-file is required: the private key `p202 extension keygen` wrote").WithHint("Make one with `p202 extension keygen --key-file <path>`.")
		}
		manifest, named, err := extensionManifest(args[0])
		if err != nil {
			return err
		}
		if _, err := extensionID(named); err != nil {
			return err
		}
		text, err := readSecretFile(keyFile, "key-file", "private key", "Make one with `p202 extension keygen --key-file <path>`.")
		if err != nil {
			return err
		}
		seed, err := base64.StdEncoding.DecodeString(text)
		if err != nil || len(seed) != ed25519.SeedSize {
			return validationError("%s does not hold a private key", keyFile).WithHint("Pass the file `p202 extension keygen` wrote.")
		}
		private := ed25519.NewKeyFromSeed(seed)
		public, ok := private.Public().(ed25519.PublicKey)
		if !ok {
			return errors.New("the private key has no Ed25519 public key")
		}
		out, err := json.MarshalIndent(extensionSignature{
			Signature: base64.StdEncoding.EncodeToString(ed25519.Sign(private, []byte(manifest))),
			PublicKey: base64.StdEncoding.EncodeToString(public),
		}, "", "  ")
		if err != nil {
			return fmt.Errorf("encoding the signature: %w", err)
		}
		path := args[0] + ".sig"
		if err := os.WriteFile(path, append(out, '\n'), 0o644); err != nil {
			return validationError("writing %s: %v", path, err).WithHint("The signature is written beside the manifest, in a directory you can write to.")
		}
		return renderLocal(map[string]interface{}{"signature_file": path, "fingerprint": extensionFingerprint(public)})
	},
}

func init() {
	for _, c := range []*cobra.Command{extensionValidateCmd, extensionInstallCmd, extensionUpgradeCmd} {
		c.Flags().String("signature-file", "", "The publisher's signature file (default <manifest>.sig when it is there)")
	}
	for _, c := range []*cobra.Command{extensionInstallCmd, extensionUpgradeCmd} {
		c.Flags().String("grant", "", "Permissions to give it, with commas, from those its manifest asks for")
		c.Flags().Bool("acknowledge-unsigned", false, "Accept a manifest that has no signature")
		c.Flags().String("trust-publisher-key", "", "The publisher's key fingerprint (ed25519:...), compared with the publisher's own word for it")
	}
	extensionUninstallCmd.Flags().BoolP("force", "f", false, "Skip the confirmation prompt")
	extensionUninstallCmd.Flags().Bool("dry-run", false, "Show what would be removed; remove nothing")
	extensionUninstallCmd.Flags().Bool("ignore-service", false, "Uninstall although its service does not confirm")
	extensionSettingsCmd.Flags().StringArray("set", nil, "name=value (repeatable)")
	extensionSettingsCmd.Flags().StringArray("set-file", nil, "name=path of a file holding the value, for a secret; - reads piped stdin (repeatable)")
	extensionSettingsCmd.Flags().StringArray("clear", nil, "Put a setting back to its default, or remove a secret (repeatable)")
	extensionKeygenCmd.Flags().String("key-file", "", "Where to write the private key")
	extensionSignCmd.Flags().String("key-file", "", "The private key file")
	extensionCmd.AddCommand(
		extensionListCmd, extensionGetCmd, extensionValidateCmd, extensionInstallCmd, extensionSettingsCmd,
		extensionAct("activate", "activate", "Turn an extension on and show its credentials once",
			"Makes its API key and signing secret and prints both. They are not shown again: give them to the\nextension's service now, or replace them with `extension rotate-credentials`.", "", false),
		extensionAct("deactivate", "deactivate", "Turn an extension off and end its credentials",
			"Its API key and signing secret stop working at once. Its settings stay.",
			"Turn %s off? Its API key and signing secret stop working at once.", true),
		extensionUpgradeCmd,
		extensionAct("rollback", "rollback", "Go back to the version an extension had before",
			"Returns to the version the current one replaced, with the permissions it had. Refused when the current\nversion says its service cannot take its records back. Nothing in the account's data is reversed.",
			"Take %s back to its version before?", true),
		extensionAct("rotate-credentials", "rotate-credentials", "Replace an extension's API key and signing secret",
			"The old ones stop working at once; the new ones are printed once.",
			"Replace the credentials of %s? The old ones stop working at once.", false),
		extensionAct("health-check", "health-check", "Ask an extension's service whether it works", "Asks its health path now, as the hourly job does.", "", false),
		extensionUninstallCmd, extensionKeygenCmd, extensionSignCmd,
	)
	rootCmd.AddCommand(extensionCmd)
}
