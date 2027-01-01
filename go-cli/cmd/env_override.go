package cmd

import (
	"strings"

	configpkg "p202/internal/config"
)

// envOverrideNote says that this run's connection comes from the environment,
// or that a named profile outranks what is set there. "" when neither.
func envOverrideNote() string {
	set := configpkg.EnvOverrides()
	if len(set) == 0 {
		return ""
	}
	names := strings.Join(set, " and ")
	if configpkg.GetActiveOverride() != "" {
		return names + " set in the environment, not used: a named profile ranks above it."
	}
	return "Connection from the environment: " + names + " (unset to use the saved profile)."
}

// connectionInUse is the address this run would use and where it and the key
// come from. A variable that cannot be read is the problem, not a fallback to
// the saved profile.
func connectionInUse() (url, urlSource, keySource, problem string) {
	p, _, err := configpkg.LoadProfileWithName(configpkg.GetActiveOverride())
	if err != nil {
		return "", "", "", err.Error()
	}
	return p.URL, p.URLSource(), p.KeySource(), ""
}

// refuseEnvForPinnedProfile stops a server that is pinned to a profile by
// name from starting on the saved one while the environment names another
// connection.
func refuseEnvForPinnedProfile(profile, who string) error {
	set := configpkg.EnvOverrides()
	if profile != "" || len(set) == 0 {
		return nil
	}
	return validationError("%s runs on a saved profile and does not use %s", who, strings.Join(set, " or ")).
		WithHint("Pass --profile <name> (`p202 config list-profiles` lists them), or unset %s.", strings.Join(set, " and "))
}

func envKeyInUse() bool {
	return configpkg.GetActiveOverride() == "" && containsString(configpkg.EnvOverrides(), configpkg.APIKeyEnv)
}
