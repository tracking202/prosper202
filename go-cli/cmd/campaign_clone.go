package cmd

import (
	"errors"
	"fmt"
	"net/http"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

// campaignCloneRoute is the release POST /campaigns/{id}/clone came in.
const campaignCloneRoute = "1.9.82"

func newCampaignCloneCmd(entity crudEntity) *cobra.Command {
	cmd := &cobra.Command{
		Use:   "clone <id>",
		Short: "Clone a campaign",
		Long: "Makes a new campaign with every setting of this one: offer URLs, payout, category,\n" +
			"rotation, payout mode, attribution model and app link. Its trackers, landing pages,\n" +
			"goals and unit economics are not copied. Without --name the copy takes the\n" +
			"campaign's name with \" (Clone)\" after it.",
		Example: "  p202 campaign clone 42 --dry-run\n" +
			"  p202 campaign clone 42 --name \"Q1 Offer (Copy)\"",
		Args: cobra.ExactArgs(1),
		RunE: func(cmd *cobra.Command, args []string) error {
			id, err := validateID(args[0])
			if err != nil {
				return withHint(err, "`p202 campaign list` shows the internal campaign ids.")
			}
			c, err := api.NewFromConfig()
			if err != nil {
				return err
			}
			name, _ := cmd.Flags().GetString("name")
			body := map[string]interface{}{}
			if name != "" {
				body["aff_campaign_name"] = name
			}
			if dryRun, _ := cmd.Flags().GetBool("dry-run"); dryRun {
				data, err := c.PostDryRun("campaigns/"+id+"/clone", body)
				if noCampaignCloneRoute(err) {
					return withHint(err, "This server cannot preview a clone: it came in Prosper202 %s. Upgrade it, or read the campaign with `p202 campaign get %s`; without --dry-run the clone still works.", campaignCloneRoute, id)
				}
				return renderClone(data, err)
			}
			idemKey, _ := cmd.Flags().GetString("idempotency-key")
			data, err := c.PostIdempotent("campaigns/"+id+"/clone", body, idemKey)
			if noCampaignCloneRoute(err) {
				data, err = composeCampaignClone(c, entity, id, name, idemKey)
			}
			return renderClone(data, err)
		},
	}
	cmd.Flags().String("name", "", "Name of the copy")
	cmd.Flags().Bool("dry-run", false, "Show the copy, create nothing")
	registerIdempotencyKeyFlag(cmd)
	return cmd
}

func renderClone(data []byte, err error) error {
	if isNotFoundErr(err) {
		return withHint(err, "`p202 campaign list` shows the internal campaign ids.")
	}
	if err != nil {
		return err
	}
	return render(data)
}

// noCampaignCloneRoute reports the router's bare 404, a server from before
// the route. The route's own 404 names the campaign.
func noCampaignCloneRoute(err error) bool {
	var apiErr *api.APIError
	return errors.As(err, &apiErr) && apiErr.Status == http.StatusNotFound && apiErr.Message == "Not found"
}

// composeCampaignClone clones on a server without the route, by reading the
// campaign and creating another from its fields. The hosted MCP server runs
// this CLI against installs of every version.
func composeCampaignClone(c *api.Client, entity crudEntity, id, name, idemKey string) ([]byte, error) {
	if err := c.BindTaskReads(); err != nil {
		return nil, err
	}
	sourceData, err := c.Get("campaigns/"+id, nil)
	if err != nil {
		return nil, err
	}
	source, err := parseDataObject(sourceData)
	if err != nil {
		return nil, fmt.Errorf("failed to parse source campaign: %w", err)
	}
	payload := cloneMutableFields(source, entity.Fields)
	if name != "" {
		payload["aff_campaign_name"] = name
	} else if sourceName, ok := payload["aff_campaign_name"].(string); ok && sourceName != "" {
		payload["aff_campaign_name"] = sourceName + " (Clone)"
	}
	return c.PostIdempotent("campaigns", payload, idemKey)
}
