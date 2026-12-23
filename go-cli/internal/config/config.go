package config

import (
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"sync"

	"p202/internal/atomicfile"
)

const defaultProfileName = "default"

// ErrNoURL and ErrNoAPIKey mark a profile that cannot reach a server yet.
// The messages wrapping them say what to run; the CLI's error path finds
// them with errors.Is to put the setup commands in the hint as well.
var (
	ErrNoURL    = errors.New("no URL configured")
	ErrNoAPIKey = errors.New("no API key configured")
)

var (
	overrideMu      sync.RWMutex
	profileOverride string
)

type Profile struct {
	URL      string            `json:"url"`
	APIKey   string            `json:"api_key"`
	Defaults map[string]string `json:"defaults,omitempty"`
	Tags     []string          `json:"tags,omitempty"`

	// Set on the copy a run uses (withEnv), never saved.
	urlFrom, keyFrom string
	keyWithheld      bool
}

type Config struct {
	// Legacy V1 fields (read for migration; omitted on V2 writes).
	URL      string            `json:"url,omitempty"`
	APIKey   string            `json:"api_key,omitempty"`
	Defaults map[string]string `json:"defaults,omitempty"`

	ActiveProfile string              `json:"active_profile,omitempty"`
	Profiles      map[string]*Profile `json:"profiles,omitempty"`
}

func Dir() string {
	home, err := os.UserHomeDir()
	if err != nil {
		home = os.TempDir()
	}
	return filepath.Join(home, ".p202")
}

func Path() string {
	return filepath.Join(Dir(), "config.json")
}

func Load() (*Config, error) {
	if c, hosted, err := hostedConfig(); hosted {
		return c, err
	}
	data, err := os.ReadFile(Path())
	if err != nil {
		if os.IsNotExist(err) {
			return &Config{}, nil
		}
		return nil, fmt.Errorf("reading config: %w", err)
	}
	var c Config
	if err := json.Unmarshal(data, &c); err != nil {
		return nil, fmt.Errorf("parsing config: %w", err)
	}
	c.normalize()
	return &c, nil
}

func (c *Config) Save() error {
	c.normalize()

	dir := Dir()
	if err := os.MkdirAll(dir, 0700); err != nil {
		return fmt.Errorf("creating config dir: %w", err)
	}

	payload := c.cloneForSave()
	data, err := json.MarshalIndent(payload, "", "  ")
	if err != nil {
		return fmt.Errorf("encoding config: %w", err)
	}
	data = append(data, '\n')

	// This file holds a bearer credential, so it is written all-or-nothing and
	// its mode is enforced on every write — os.WriteFile's mode argument applies
	// only when it creates the file, so a config that already existed as 0644
	// would have kept those permissions forever.
	if err := atomicfile.Write(Path(), data, 0600); err != nil {
		return fmt.Errorf("writing config: %w", err)
	}
	return nil
}

func (c *Config) Validate() error {
	p, _, err := c.resolveProfile(getProfileOverride())
	if err != nil {
		return err
	}
	return p.Validate()
}

func (p *Profile) Validate() error {
	if p.URL == "" {
		return fmt.Errorf("%w. Run: p202 config set-url <url>", ErrNoURL)
	}
	if p.keyWithheld {
		return p.withheldError()
	}
	if p.APIKey == "" {
		return fmt.Errorf("%w. Run: p202 config set-key <key>", ErrNoAPIKey)
	}
	return nil
}

func (c *Config) MaskedKey() string {
	p, _, err := c.resolveProfile(getProfileOverride())
	if err != nil {
		return "(not set)"
	}
	return p.MaskedKey()
}

func (p *Profile) MaskedKey() string {
	k := p.APIKey
	if k == "" {
		return "(not set)"
	}
	if len(k) <= 8 {
		return strings.Repeat("*", len(k))
	}
	return k[:4] + "..." + k[len(k)-4:]
}

func (p *Profile) GetDefault(key string) string {
	if p.Defaults == nil {
		return ""
	}
	return p.Defaults[key]
}

func (p *Profile) SetDefault(key, value string) {
	if p.Defaults == nil {
		p.Defaults = map[string]string{}
	}
	p.Defaults[key] = value
}

func (p *Profile) DeleteDefault(key string) bool {
	if p.Defaults == nil {
		return false
	}
	if _, exists := p.Defaults[key]; !exists {
		return false
	}
	delete(p.Defaults, key)
	if len(p.Defaults) == 0 {
		p.Defaults = nil
	}
	return true
}

func (c *Config) GetDefault(key string) string {
	p, _, err := c.resolveProfile(getProfileOverride())
	if err != nil {
		return ""
	}
	return p.GetDefault(key)
}

func (c *Config) SetDefault(key, value string) {
	p, _ := c.ensureWritableProfile()
	p.SetDefault(key, value)
}

func (c *Config) DeleteDefault(key string) bool {
	p, _ := c.ensureWritableProfile()
	return p.DeleteDefault(key)
}

func (c *Config) ResolveProfile(name string) (*Profile, error) {
	p, _, err := c.resolveProfile(name)
	return p, err
}

func (c *Config) ResolveProfileWithName(name string) (*Profile, string, error) {
	return c.resolveProfile(name)
}

func (c *Config) ProfileNames() []string {
	return profileNames(c.Profiles)
}

func (c *Config) EnsureProfile(name string) (*Profile, string, error) {
	c.normalize()

	target := strings.TrimSpace(name)
	if target == "" {
		target = strings.TrimSpace(c.ActiveProfile)
	}
	if target == "" {
		target = defaultProfileName
	}

	if len(c.Profiles) == 0 {
		c.Profiles = map[string]*Profile{
			target: {},
		}
		c.ActiveProfile = target
		return c.Profiles[target], target, nil
	}

	if p, ok := c.Profiles[target]; ok && p != nil {
		if strings.TrimSpace(c.ActiveProfile) == "" {
			c.ActiveProfile = target
		}
		return p, target, nil
	}

	return nil, "", fmt.Errorf("profile %q not found. available profiles: %s", target, strings.Join(profileNames(c.Profiles), ", "))
}

func (c *Config) ResolveGroup(tag string) []string {
	normalized := strings.ToLower(strings.TrimSpace(tag))
	if normalized == "" || len(c.Profiles) == 0 {
		return nil
	}
	out := make([]string, 0)
	for name, p := range c.Profiles {
		// `"profiles":{"x":null}` unmarshals to a nil entry. Every other
		// accessor guards against it; ranging p.Tags here panicked.
		if p == nil {
			continue
		}
		for _, t := range p.Tags {
			if strings.ToLower(strings.TrimSpace(t)) == normalized {
				out = append(out, name)
				break
			}
		}
	}
	sort.Strings(out)
	return out
}

func LoadProfile() (*Profile, error) {
	p, _, err := LoadProfileWithName("")
	return p, err
}

// LoadProfileWithName is the profile a run uses. Only one nobody named takes
// the P202_URL and P202_API_KEY overrides.
func LoadProfileWithName(name string) (*Profile, string, error) {
	cfg, err := Load()
	if err != nil {
		return nil, "", err
	}

	candidate := strings.TrimSpace(name)
	if candidate == "" {
		candidate = getProfileOverride()
	}

	p, resolvedName, err := cfg.resolveProfile(candidate)
	if err != nil {
		return nil, "", err
	}
	if candidate == "" {
		if p, err = p.withEnv(); err != nil {
			return nil, "", err
		}
	}

	return p, resolvedName, nil
}

func SetActiveOverride(name string) {
	overrideMu.Lock()
	defer overrideMu.Unlock()
	profileOverride = strings.TrimSpace(name)
}

func ResetActiveOverride() {
	SetActiveOverride("")
}

// GetActiveOverride returns the current profile override, if any.
func GetActiveOverride() string {
	return getProfileOverride()
}

func getProfileOverride() string {
	overrideMu.RLock()
	defer overrideMu.RUnlock()
	return strings.TrimSpace(profileOverride)
}

// normalize folds the legacy V1 top-level url/api_key/defaults into the
// profiles map and then clears them.
//
// Consuming them exactly once is what makes later writes stick. Previously the
// fields survived migration and Save() re-applied them over the active profile
// on every write, so on any config upgraded from V1 `config set-key` and
// `config set-url` silently reverted to the old value — the credential the user
// just typed was discarded and the stale one written back.
func (c *Config) normalize() {
	if len(c.Profiles) == 0 {
		if c.URL == "" && c.APIKey == "" && len(c.Defaults) == 0 {
			return
		}
		// Migrate into the profile active_profile actually names. Hardcoding
		// "default" here while leaving ActiveProfile pointing elsewhere orphaned
		// the credential: every command then failed with `profile "prod" not
		// found` — including `config set-key`/`set-url`, which resolve through
		// EnsureProfile, so the CLI could not repair its own config. The sibling
		// branch below already creates the profile ActiveProfile names.
		target := strings.TrimSpace(c.ActiveProfile)
		if target == "" {
			target = defaultProfileName
		}
		c.Profiles = map[string]*Profile{
			target: {
				URL:      c.URL,
				APIKey:   c.APIKey,
				Defaults: cloneDefaults(c.Defaults),
			},
		}
		c.ActiveProfile = target
		c.clearLegacy()
		return
	}

	// Profiles already exist, so a hand-edited or partially-upgraded file may
	// carry both shapes. Fold the legacy half into the active profile once.
	c.mergeLegacyIntoProfile()
	c.clearLegacy()
}

func (c *Config) clearLegacy() {
	c.URL = ""
	c.APIKey = ""
	c.Defaults = nil
}

func (c *Config) mergeLegacyIntoProfile() {
	if len(c.Profiles) == 0 {
		return
	}
	if c.URL == "" && c.APIKey == "" && len(c.Defaults) == 0 {
		return
	}

	targetName := strings.TrimSpace(c.ActiveProfile)
	if targetName == "" {
		targetName = defaultProfileName
	}
	// Create the target when active_profile names a profile the map does not
	// contain (a hand-edited file). Returning early instead would let normalize()
	// clear the legacy fields with nothing to clear them into, silently dropping
	// the only credential such a config has. Merging into an arbitrary other
	// profile would be worse — it would move a credential somewhere unasked.
	target := c.Profiles[targetName]
	if target == nil {
		target = &Profile{}
		c.Profiles[targetName] = target
	}
	if strings.TrimSpace(c.ActiveProfile) == "" {
		c.ActiveProfile = targetName
	}

	if c.URL != "" {
		target.URL = c.URL
	}
	if c.APIKey != "" {
		target.APIKey = c.APIKey
	}
	for k, v := range c.Defaults {
		target.SetDefault(k, v)
	}
}

// cloneForSave builds the on-disk payload. Callers reach it only through
// Save(), which normalizes first, so the legacy V1 fields are always empty by
// this point and are never written back — the file is V2-only going forward.
func (c *Config) cloneForSave() *Config {
	out := &Config{
		ActiveProfile: strings.TrimSpace(c.ActiveProfile),
		Profiles:      cloneProfiles(c.Profiles),
	}

	if len(out.Profiles) > 0 && out.ActiveProfile == "" {
		if _, ok := out.Profiles[defaultProfileName]; ok {
			out.ActiveProfile = defaultProfileName
		} else if names := profileNames(out.Profiles); len(names) > 0 {
			out.ActiveProfile = names[0]
		}
	}

	return out
}

func (c *Config) ensureWritableProfile() (*Profile, string) {
	if len(c.Profiles) == 0 {
		c.normalize()
	}
	if len(c.Profiles) == 0 {
		c.Profiles = map[string]*Profile{}
	}

	name := strings.TrimSpace(c.ActiveProfile)
	if name == "" {
		name = getProfileOverride()
	}
	if name == "" {
		name = defaultProfileName
	}

	p, ok := c.Profiles[name]
	if !ok || p == nil {
		p = &Profile{}
		c.Profiles[name] = p
	}
	if strings.TrimSpace(c.ActiveProfile) == "" {
		c.ActiveProfile = name
	}

	return p, name
}

// ExecProfileEnv names the one profile an exec child may resolve. Read at
// resolution, so every way a command names a profile (--profile, sync's
// --from/--to, report --profiles, a shell `use`) meets the same check.
const ExecProfileEnv = "P202_EXEC_PROFILE"

// ExecProfileError refuses a profile other than the one exec assigned.
type ExecProfileError struct{ Assigned, Requested string }

func (e *ExecProfileError) Error() string {
	return fmt.Sprintf("exec runs this command for profile %q, so it cannot use profile %q; nothing further was sent. "+
		"Remove --profile, --group, --from, --to and `use` from the command and choose profiles with exec --profiles. Compare whoami before retrying", e.Assigned, e.Requested)
}

func (c *Config) resolveProfile(name string) (*Profile, string, error) {
	p, resolved, err := c.resolveProfileUnchecked(name)
	if err != nil {
		return nil, "", err
	}
	if assigned := strings.TrimSpace(os.Getenv(ExecProfileEnv)); assigned != "" && resolved != assigned {
		return nil, "", &ExecProfileError{Assigned: assigned, Requested: resolved}
	}
	return p, resolved, nil
}

func (c *Config) resolveProfileUnchecked(name string) (*Profile, string, error) {
	c.normalize()

	target := strings.TrimSpace(name)
	if target == "" {
		target = strings.TrimSpace(c.ActiveProfile)
	}
	if target == "" {
		target = defaultProfileName
	}

	if len(c.Profiles) == 0 {
		// normalize() has already folded any legacy fields into a profile, so an
		// empty map here means a genuinely unconfigured CLI.
		if target == defaultProfileName {
			return &Profile{}, target, nil
		}
		return nil, "", fmt.Errorf("profile %q not found. available profiles: (none)", target)
	}

	p, ok := c.Profiles[target]
	if ok && p != nil {
		return p, target, nil
	}

	return nil, "", fmt.Errorf("profile %q not found. available profiles: %s", target, strings.Join(profileNames(c.Profiles), ", "))
}

func cloneDefaults(in map[string]string) map[string]string {
	if len(in) == 0 {
		return nil
	}
	out := make(map[string]string, len(in))
	for k, v := range in {
		out[k] = v
	}
	return out
}

func cloneProfiles(in map[string]*Profile) map[string]*Profile {
	if len(in) == 0 {
		return nil
	}
	out := make(map[string]*Profile, len(in))
	for name, p := range in {
		if p == nil {
			continue
		}
		cp := &Profile{
			URL:      p.URL,
			APIKey:   p.APIKey,
			Defaults: cloneDefaults(p.Defaults),
			Tags:     append([]string(nil), p.Tags...),
		}
		out[name] = cp
	}
	return out
}

func profileNames(profiles map[string]*Profile) []string {
	names := make([]string, 0, len(profiles))
	for name := range profiles {
		names = append(names, name)
	}
	sort.Strings(names)
	return names
}
