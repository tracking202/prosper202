package protocol

import (
	"errors"
	"fmt"
	"regexp"
	"time"
)

// Operation is one of the six things a job may ask for. There is no other,
// and none takes a command, a path, an address or an environment.
type Operation string

const (
	Preflight Operation = "preflight"
	Database  Operation = "database"
	Release   Operation = "release"
	Cron      Operation = "cron"
	Verify    Operation = "verify"
	Upgrade   Operation = "upgrade"
)

// Operations is the allowlist.
var Operations = []Operation{Preflight, Database, Release, Cron, Verify, Upgrade}

const jobLongest = time.Hour

var (
	idPattern      = regexp.MustCompile(`\A[A-Za-z0-9_-]{16,64}\z`)
	hostPattern    = regexp.MustCompile(`\A[A-Za-z0-9_-]{8,64}\z`)
	sitePattern    = regexp.MustCompile(`\A[a-z0-9](?:[a-z0-9-]{0,30}[a-z0-9])?\z`)
	versionPattern = regexp.MustCompile(`\A(?:0|[1-9][0-9]{0,3})(?:\.(?:0|[1-9][0-9]{0,3})){2}\z`)
	sha256Pattern  = regexp.MustCompile(`\A[0-9a-f]{64}\z`)
)

// IsSite says whether name may name a site.
func IsSite(name string) bool { return sitePattern.MatchString(name) }

// IsID says whether id may be a job's or a lease's. One is a file name here.
func IsID(id string) bool { return idPattern.MatchString(id) }

// IsHost says whether id may be a host's.
func IsHost(id string) bool { return hostPattern.MatchString(id) }

// Job is a verified job. Site is a name the host's own operator gave a
// directory; the directory itself is never on the wire.
type Job struct {
	ID        string
	LeaseID   string
	Expires   time.Time
	Operation Operation
	Site      string
	Version   string // release and upgrade
	SHA256    string // release and upgrade
}

// NeedsRelease says whether the release's zip goes with the job.
func (j Job) NeedsRelease() bool { return j.Operation == Release || j.Operation == Upgrade }

// OpenJob verifies an envelope. The replay check is its caller's, since it is
// what remembers.
func OpenJob(envelope, server, host string, keys []Key, now time.Time) (Job, error) {
	claims, err := open(envelope, TypeJob, keys)
	if err != nil {
		return Job{}, err
	}
	for _, check := range []struct{ name, want string }{{"iss", server}, {"aud", host}} {
		got, err := claims.String(check.name)
		if err != nil {
			return Job{}, err
		}
		if got != check.want {
			return Job{}, fmt.Errorf("its %s is not this host's", check.name)
		}
	}
	var job Job
	if job.Expires, err = window(claims, now, jobLongest); err != nil {
		return Job{}, err
	}
	for name, into := range map[string]*string{"jti": &job.ID, "lease_id": &job.LeaseID} {
		if *into, err = claims.String(name); err != nil {
			return Job{}, err
		}
		if !idPattern.MatchString(*into) {
			return Job{}, fmt.Errorf("its %s is not an id", name)
		}
	}
	operation, err := claims.String("operation")
	if err != nil {
		return Job{}, err
	}
	job.Operation = Operation(operation)
	raw, ok := claims.fields["parameters"]
	if !ok {
		return Job{}, errors.New(`"parameters" is missing`)
	}
	delete(claims.fields, "parameters")
	if err := claims.Rest(); err != nil {
		return Job{}, err
	}
	parameters, err := ParseObject(raw)
	if err != nil {
		return Job{}, fmt.Errorf("parameters: %w", err)
	}
	if err := job.readParameters(parameters); err != nil {
		return Job{}, err
	}
	return job, nil
}

func (j *Job) readParameters(p *Object) error {
	switch j.Operation {
	case Preflight, Database, Release, Cron, Verify, Upgrade:
	default:
		return fmt.Errorf("%q is not an operation this agent has", string(j.Operation))
	}
	wanted := []struct {
		name    string
		pattern *regexp.Regexp
		into    *string
	}{{"site", sitePattern, &j.Site}}
	if j.NeedsRelease() {
		wanted = append(wanted, struct {
			name    string
			pattern *regexp.Regexp
			into    *string
		}{"version", versionPattern, &j.Version}, struct {
			name    string
			pattern *regexp.Regexp
			into    *string
		}{"sha256", sha256Pattern, &j.SHA256})
	}
	for _, field := range wanted {
		value, err := p.String(field.name)
		if err != nil {
			return fmt.Errorf("parameters: %w", err)
		}
		if !field.pattern.MatchString(value) {
			return fmt.Errorf("parameters: %q is not a %s", value, field.name)
		}
		*field.into = value
	}
	if j.Operation == Upgrade {
		var taken bool
		if err := p.take("backup_taken", &taken); err != nil {
			return fmt.Errorf("parameters: %w", err)
		}
		if !taken {
			return errors.New("parameters: an upgrade needs a backup to have been taken")
		}
	}
	if err := p.Rest(); err != nil {
		return fmt.Errorf("parameters: %w", err)
	}
	return nil
}
