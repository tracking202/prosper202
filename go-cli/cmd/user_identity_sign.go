package cmd

import (
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"net/url"
	"regexp"
	"strings"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

// The worked example in the help is tests/fixtures/app-sdk-contract/customer-id.json's,
// whose signatures were computed independently of this code and of the server's
// (TestCustSigHelpIsTheSharedVector).
const (
	custSigExampleKey = "8d2f6a0c4b1e9f7d3a5c2e8b6f0d4a1c9e7b5d3f1a8c6e4b2d0f9a7c5e3b1d8f"
	custSigExampleID  = "u-829"
	custSigExampleSig = "c21cbbf0bddfc93538dd9329f809dbb663e3029dc51fb6c145dc2fbae3e670b4"
)

const custSigHelp = "  cust_sig = hex(HMAC-SHA256(key, \"<cust_type>:<cust>\"))\n\n" +
	"key        the linking key decoded from hex to its 32 bytes, not the 64 characters\n" +
	"cust       the customer id, without spaces around it. An email digest is signed in\n" +
	"           lower case; every other id is signed exactly as written, case included\n" +
	"cust_type  custom (used when none is sent), email_md5, email_sha256, esp_id,\n" +
	"           merchant_id or subid. It is part of what is signed\n" +
	"cust_sig   64 hex characters, in either case\n\n" +
	"Sign the id as it is, then URL-encode the values in the link:\n" +
	"cust=<id>&cust_type=<type>&cust_sig=<sig>. A tracking link (dl.php, rtr.php), a\n" +
	"landing page's URL, the conversion pixels (gpx.php, upx.php) and the postback (gpb.php)\n" +
	"take them. POST /conversions takes customer_ref with no signature: the API key vouches.\n\n" +
	"A test vector to check your code against (this key is an example, not yours):\n" +
	"  linking_key  " + custSigExampleKey + "\n" +
	"  signed text  custom:" + custSigExampleID + "\n" +
	"  cust_sig     " + custSigExampleSig + "\n\n" +
	"`p202 user identity-key sign --cust <id>` signs an id with your own key."

var userIdentityKeySignCmd = &cobra.Command{
	Use:   "sign [user_id]",
	Short: "Print the cust_sig of a customer id, to check your server's signature against",
	Long: "Signs one customer id with the account's identity linking key and prints cust_sig, the\n" +
		"text that was signed and the URL parameters to send. The signing happens here: the\n" +
		"customer id is not sent anywhere. Without user_id it is the account the configured API\n" +
		"key acts as. -q prints the signature alone.\n\n" +
		"--key-stdin signs with a linking key read from stdin instead, without calling the\n" +
		"server.\n\n" + custSigHelp,
	Example: "  p202 user identity-key sign --cust u-829\n" +
		"  p202 user identity-key sign 1 --cust AbC-9 --cust-type merchant_id\n\n" +
		"  # The test vector above\n" +
		"  echo " + custSigExampleKey + " | p202 user identity-key sign --key-stdin --cust " + custSigExampleID,
	Args: cobra.MaximumNArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		cust, _ := cmd.Flags().GetString("cust")
		if !cmd.Flags().Changed("cust") {
			return validationError("--cust is required").
				WithHint("Give the customer id your server signs, e.g. `p202 user identity-key sign --cust u-829`.")
		}
		custType := enumValue(cmd, "cust_type")
		if custType == "" {
			custType = "custom"
		}
		cust, err := canonicalCust(cust, custType)
		if err != nil {
			return err
		}
		key, err := linkingKeyFor(cmd, args)
		if err != nil {
			return err
		}
		sig, err := signCust(key, custType, cust)
		if err != nil {
			return err
		}
		if quietOutput {
			fmt.Println(sig)
			return nil
		}
		encoded, err := json.Marshal(map[string]interface{}{"data": map[string]interface{}{
			"cust":       cust,
			"cust_type":  custType,
			"signed":     custType + ":" + cust,
			"cust_sig":   sig,
			"parameters": "cust=" + url.QueryEscape(cust) + "&cust_type=" + custType + "&cust_sig=" + sig,
		}})
		if err != nil {
			return fmt.Errorf("encoding the signature: %w", err)
		}
		return render(encoded)
	},
}

var (
	linkingKeyRe = regexp.MustCompile(`^[0-9a-f]{64}$`)
	hexDigestRe  = map[string]*regexp.Regexp{
		"email_md5":    regexp.MustCompile(`^[0-9a-f]{32}$`),
		"email_sha256": regexp.MustCompile(`^[0-9a-f]{64}$`),
	}
)

// canonicalCust is the id as CustomerId::canonical() signs it: trimmed as PHP
// trims, and an email digest in lower case.
func canonicalCust(cust, custType string) (string, error) {
	cust = strings.Trim(cust, " \t\n\r\x00\x0b")
	if cust == "" {
		return "", validationError("--cust was given an empty value").
			WithHint("Give the customer id your server signs, e.g. --cust u-829.")
	}
	if re := hexDigestRe[custType]; re != nil {
		cust = strings.ToLower(cust)
		if !re.MatchString(cust) {
			length := map[string]int{"email_md5": 32, "email_sha256": 64}[custType]
			return "", validationError("--cust is not an %s digest: it takes %d hex characters", strings.TrimPrefix(custType, "email_"), length).
				WithHint("Pass the hex digest, never the address itself; for an id that is not a digest use --cust-type custom.")
		}
	}
	return cust, nil
}

func signCust(keyHex, custType, cust string) (string, error) {
	if !linkingKeyRe.MatchString(keyHex) {
		return "", validationError("the linking key is not 64 lower-case hex characters").
			WithHint("Use linking_key from `p202 user identity-key get <user_id>` exactly as shown.")
	}
	key, err := hex.DecodeString(keyHex)
	if err != nil {
		return "", fmt.Errorf("decoding the linking key: %w", err)
	}
	mac := hmac.New(sha256.New, key)
	mac.Write([]byte(custType + ":" + cust))
	return hex.EncodeToString(mac.Sum(nil)), nil
}

// linkingKeyFor is the key to sign with: stdin's under --key-stdin, else the
// account's.
func linkingKeyFor(cmd *cobra.Command, args []string) (string, error) {
	if fromStdin, _ := cmd.Flags().GetBool("key-stdin"); fromStdin {
		if len(args) > 0 {
			return "", validationError("--key-stdin signs with the key from stdin, so it takes no user_id").
				WithHint("Drop the user id, or drop --key-stdin to sign with that user's own key.")
		}
		key, err := readSecret("Linking key (hidden): ")
		return strings.TrimSpace(key), err
	}
	userID := ""
	if len(args) == 1 {
		id, err := validateID(args[0])
		if err != nil {
			return "", withHint(err, "user_id is an id from `p202 user list`; leave it out for the account your API key acts as.")
		}
		userID = id
	}
	c, err := api.NewFromConfig()
	if err != nil {
		return "", err
	}
	if userID == "" {
		p, err := fetchPrincipal(c)
		if err != nil {
			return "", err
		}
		userID = fmt.Sprint(p.UserID)
	}
	data, err := c.Get("users/"+userID+"/identity-key", nil)
	if err != nil {
		return "", err
	}
	obj, err := parseDataObject(data)
	if err != nil {
		return "", fmt.Errorf("parsing the identity key response: %w", err)
	}
	key, _ := obj["linking_key"].(string)
	if !linkingKeyRe.MatchString(key) {
		return "", &CLIError{Category: "server", ExitCode: ExitServer,
			Message: "the server's answer has no usable linking_key",
			Hint:    "Read it with `p202 user identity-key get " + userID + "`, and check the server with `p202 system health`."}
	}
	return key, nil
}

func init() {
	userIdentityKeySignCmd.Flags().String("cust", "", "Customer id to sign, as your server knows it (required)")
	userIdentityKeySignCmd.Flags().String("cust_type", "", "What kind of id it is (default custom): {values}")
	enumFlag(userIdentityKeySignCmd, "cust_type", newEnum(ltvAliasTypes, enumFoldCase()))
	userIdentityKeySignCmd.Flags().Bool("key-stdin", false, "Read the linking key from stdin instead of the server")
}
