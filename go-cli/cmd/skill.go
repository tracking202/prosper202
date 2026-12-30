package cmd

import (
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"regexp"
	"strings"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

// Media buyer skills: instructions an AI assistant follows to audit an ad
// account, review a week, clean up search terms or check creatives for
// fatigue, reading the figures itself with the report tools. The server
// writes each one for the settings given (reports/skills); `skill install`
// puts them where Claude Code finds them.

var skillCmd = &cobra.Command{
	Use:     "skill",
	Aliases: []string{"skills"},
	Short:   "Media buyer skills for an AI assistant: audit, weekly review, search terms, creative fatigue, budget decisions",
	Long: "Each skill is a SKILL.md that tells an AI assistant how to do one media buying job with\n" +
		"Prosper202's report tools. It holds your settings, never a figure from your data: the\n" +
		"assistant reads those itself, through its own connection's access.\n\n" +
		"  p202 skill list\n" +
		"  p202 skill show ad-account-audit --business store --target 3\n" +
		"  p202 skill install --business leads --target 40      # into ~/.claude/skills\n" +
		"  p202 skill install weekly-performance-review --project\n" +
		"  p202 skill check ./my-skill                           # exits 1 listing any problems",
}

// skillIDPattern is a skill's name, which is also its folder: install
// writes under it, so it is checked here whatever the server answered.
var skillIDPattern = regexp.MustCompile(`^[a-z0-9]+(-[a-z0-9]+)*$`)

var skillSettingFlags = []string{"business", "target", "currency", "conversion", "late-days", "week-start"}

func registerSkillSettingFlags(cmd *cobra.Command) {
	cmd.Flags().String("business", "", "What the account sells, which sets the target's kind and the conversion's name")
	enumFlag(cmd, "business", newEnum([]string{"leads", "store", "saas", "app"}, enumFoldCase()))
	cmd.Flags().String("target", "", "Target CPA in the account's currency, or target ROAS for --business store (e.g. 3 for 300%)")
	cmd.Flags().String("currency", "", "Three-letter currency code (default the account's)")
	cmd.Flags().String("conversion", "", "What the account calls a conversion (default lead, purchase, trial or install)")
	cmd.Flags().String("late-days", "", "Days a conversion can arrive after its click; the latest days are read as incomplete (0-90, default 3)")
	cmd.Flags().String("week-start", "", "First day of the account's week")
	enumFlag(cmd, "week-start", newEnum([]string{"mon", "sun"}, enumFoldCase()))
}

// skillSettingParams sends only the settings given: the server's defaults
// (and the account's currency) fill the rest. Enum flags fold case here, and
// the server's lists do not, so their canonical value is what is sent.
func skillSettingParams(cmd *cobra.Command) map[string]string {
	params := map[string]string{}
	for _, name := range skillSettingFlags {
		if f := cmd.Flags().Lookup(name); f != nil && f.Changed {
			v := f.Value.String()
			if enumSpecs[f] != nil {
				v = enumValue(cmd, name)
			}
			params[strings.ReplaceAll(name, "-", "_")] = v
		}
	}
	return params
}

func checkSkillID(id string) error {
	if !skillIDPattern.MatchString(id) || len(id) > 64 {
		return validationError("%q is not a skill name: lower-case letters, digits and single hyphens", id).
			WithHint("Run `p202 skill list` for the skills' names.")
	}
	return nil
}

var skillListCmd = &cobra.Command{
	Use:   "list",
	Short: "List the skills, with the settings they would be written for",
	Args:  cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("reports/skills", skillSettingParams(cmd))
		if err != nil {
			return err
		}
		return render(data)
	},
}

var skillShowCmd = &cobra.Command{
	Use:   "show <skill>",
	Short: "Show one skill's SKILL.md, written for your settings",
	Long: "Answers the skill's summary, the settings it was written for and its SKILL.md\n" +
		"(skill_md). --markdown prints the SKILL.md alone, to save or paste.",
	Args: cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := checkSkillID(args[0]); err != nil {
			return err
		}
		markdown, _ := cmd.Flags().GetBool("markdown")
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("reports/skills/"+args[0], skillSettingParams(cmd))
		if err != nil {
			return err
		}
		if !markdown {
			return render(data)
		}
		skill, err := decodeSkill(data, args[0])
		if err != nil {
			return err
		}
		fmt.Print(skill.Markdown)
		return nil
	},
}

type skillAnswer struct {
	ID       string `json:"id"`
	Markdown string `json:"skill_md"`
}

// decodeSkill reads a GET reports/skills/{id} answer, which must be the
// skill asked for and carry its text.
func decodeSkill(data []byte, want string) (skillAnswer, error) {
	var answer struct {
		Data skillAnswer `json:"data"`
	}
	if err := json.Unmarshal(data, &answer); err != nil {
		return skillAnswer{}, fmt.Errorf("reading the skill %s: %w", want, err)
	}
	if answer.Data.ID != want || answer.Data.Markdown == "" {
		return skillAnswer{}, fmt.Errorf("the server's answer for the skill %s is not that skill's SKILL.md (id %q)", want, answer.Data.ID)
	}
	return answer.Data, nil
}

// skillInstallDir is where install writes: --dir, or .claude/skills in the
// current directory for --project, or ~/.claude/skills, where Claude Code
// reads personal skills.
func skillInstallDir(cmd *cobra.Command) (string, error) {
	dir, _ := cmd.Flags().GetString("dir")
	project, _ := cmd.Flags().GetBool("project")
	if dir != "" && project {
		return "", validationError("--dir and --project both say where to install").
			WithHint("Give one: --project for .claude/skills here, or --dir for any other folder.")
	}
	if dir != "" {
		return dir, nil
	}
	if project {
		return filepath.Join(".claude", "skills"), nil
	}
	home, err := os.UserHomeDir()
	if err != nil {
		return "", withHint(fmt.Errorf("finding your home folder: %w", err), "Give the folder with --dir.")
	}
	return filepath.Join(home, ".claude", "skills"), nil
}

type skillWrite struct {
	Skill string `json:"skill"`
	Path  string `json:"path"`
	State string `json:"state"`
}

var skillInstallCmd = &cobra.Command{
	Use:   "install [skill...]",
	Short: "Write the skills into Claude Code's skills folder",
	Long: "Writes <folder>/<skill>/SKILL.md for each skill named, or for every skill. The folder is\n" +
		"~/.claude/skills (personal), .claude/skills here with --project, or --dir. A SKILL.md that\n" +
		"is already there with other text is left alone unless --force is given; nothing is written\n" +
		"until every skill has been read and checked.\n\n" +
		"For claude.ai, download the ZIPs from My Account › AI Skills instead.",
	RunE: func(cmd *cobra.Command, args []string) error {
		for _, id := range args {
			if err := checkSkillID(id); err != nil {
				return err
			}
		}
		dir, err := skillInstallDir(cmd)
		if err != nil {
			return err
		}
		force, _ := cmd.Flags().GetBool("force")
		params := skillSettingParams(cmd)
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		ids := args
		if len(ids) == 0 {
			data, err := c.Get("reports/skills", params)
			if err != nil {
				return err
			}
			var list struct {
				Data struct {
					Skills []struct {
						ID string `json:"id"`
					} `json:"skills"`
				} `json:"data"`
			}
			if err := json.Unmarshal(data, &list); err != nil {
				return fmt.Errorf("reading the skills list: %w", err)
			}
			for _, s := range list.Data.Skills {
				if err := checkSkillID(s.ID); err != nil {
					return fmt.Errorf("the server listed a skill this command cannot write: %w", err)
				}
				ids = append(ids, s.ID)
			}
			if len(ids) == 0 {
				return fmt.Errorf("the server listed no skills")
			}
		}
		var writes []skillWrite
		texts := map[string][]byte{}
		var conflicts []string
		for _, id := range ids {
			if _, seen := texts[id]; seen {
				continue
			}
			data, err := c.Get("reports/skills/"+id, params)
			if err != nil {
				return err
			}
			skill, err := decodeSkill(data, id)
			if err != nil {
				return err
			}
			path := filepath.Join(dir, id, "SKILL.md")
			texts[id] = []byte(skill.Markdown)
			state := "written"
			old, err := os.ReadFile(path)
			switch {
			case err == nil && bytes.Equal(old, texts[id]):
				state = "unchanged"
			case err == nil && force:
				state = "replaced"
			case err == nil:
				conflicts = append(conflicts, path)
			case !errors.Is(err, fs.ErrNotExist):
				return fmt.Errorf("reading %s: %w", path, err)
			}
			writes = append(writes, skillWrite{Skill: id, Path: path, State: state})
		}
		if len(conflicts) > 0 {
			return validationError("%s already there with other text, so nothing was written", strings.Join(conflicts, ", ")).
				WithHint("Add --force to replace it, or install somewhere else with --dir.")
		}
		for _, w := range writes {
			if w.State == "unchanged" {
				continue
			}
			if err := os.MkdirAll(filepath.Dir(w.Path), 0o755); err != nil {
				return fmt.Errorf("making %s: %w", filepath.Dir(w.Path), err)
			}
			if err := os.WriteFile(w.Path, texts[w.Skill], 0o644); err != nil {
				return fmt.Errorf("writing %s: %w", w.Path, err)
			}
		}
		out, err := json.Marshal(map[string]interface{}{"data": map[string]interface{}{"dir": dir, "skills": writes}})
		if err != nil {
			return fmt.Errorf("encoding the result: %w", err)
		}
		return render(out)
	},
}

var skillCheckCmd = &cobra.Command{
	Use:   "check <SKILL.md or folder>",
	Short: "Check a SKILL.md you wrote or changed against the skill format",
	Long: "Sends the file's text to the server, which answers ok and the problems it found (the\n" +
		"name's form and its folder, the description's length, unknown fields, the body's length).\n" +
		"Stores nothing. Given a folder, it checks the SKILL.md inside it and that the name matches\n" +
		"the folder's; given a file, the name is checked against --folder when it is set. Problems\n" +
		"exit 1 with each one listed.",
	Args: cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		path := args[0]
		folder, _ := cmd.Flags().GetString("folder")
		if info, err := os.Stat(path); err == nil && info.IsDir() {
			path = filepath.Join(path, "SKILL.md")
			if folder == "" {
				if abs, err := filepath.Abs(args[0]); err == nil {
					if base := filepath.Base(abs); base != string(filepath.Separator) && base != "." {
						folder = base
					}
				}
			}
		}
		text, err := os.ReadFile(path)
		if err != nil {
			return withHint(fmt.Errorf("reading %s: %w", path, err), "Give the path of a SKILL.md, or of the folder that holds it.")
		}
		if len(text) == 0 {
			return validationError("%s is empty", path)
		}
		body := map[string]interface{}{"skill_md": string(text)}
		if folder != "" {
			body["folder"] = folder
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Post("reports/skills/check", body)
		if err != nil {
			return err
		}
		var answer struct {
			Data struct {
				OK       *bool    `json:"ok"`
				Problems []string `json:"problems"`
			} `json:"data"`
		}
		if err := json.Unmarshal(data, &answer); err != nil {
			return fmt.Errorf("reading the check's answer: %w", err)
		}
		if answer.Data.OK == nil {
			return fmt.Errorf("the server's answer to the check says neither ok nor not ok")
		}
		if !*answer.Data.OK {
			if len(answer.Data.Problems) == 0 {
				return validationError("%s fails the skill format check", path).
					WithHint("Run p202 skill show <id> --markdown to see a SKILL.md that passes.")
			}
			return validationError("%s fails the skill format check:\n- %s", path, strings.Join(answer.Data.Problems, "\n- ")).
				WithHint("Fix each problem listed, then run p202 skill check again.")
		}
		return render(data)
	},
}

func init() {
	registerSkillSettingFlags(skillListCmd)
	registerSkillSettingFlags(skillShowCmd)
	skillShowCmd.Flags().Bool("markdown", false, "Print the SKILL.md alone")
	registerSkillSettingFlags(skillInstallCmd)
	skillInstallCmd.Flags().String("dir", "", "Install into this folder (each skill in a folder of its own)")
	skillInstallCmd.Flags().Bool("project", false, "Install into .claude/skills in the current folder")
	skillInstallCmd.Flags().Bool("force", false, "Replace a SKILL.md that is there with other text")
	skillCheckCmd.Flags().String("folder", "", "The name of the folder the SKILL.md will go in, which its name must match (default: the folder given)")
	skillCmd.AddCommand(skillListCmd, skillShowCmd, skillInstallCmd, skillCheckCmd)
	rootCmd.AddCommand(skillCmd)
}
