package protocol

import (
	"errors"
	"fmt"
	"regexp"
	"time"
	"unicode/utf8"
)

// Operation is one of the seven things a job may ask for. There is no other,
// and none takes a command, a path, an address to fetch or an environment.
type Operation string

const (
	Provision Operation = "provision"
	Verify    Operation = "verify"
	Suspend   Operation = "suspend"
	Resume    Operation = "resume"
	Invite    Operation = "invite"
	Terminate Operation = "terminate"
	Upgrade   Operation = "upgrade"
)

// Operations is the allowlist.
var Operations = []Operation{Provision, Verify, Suspend, Resume, Invite, Terminate, Upgrade}

// jobLongest is the longest lease a control plane may be set to.
const jobLongest = 12 * time.Hour

// form is what a value has to look like.
type form struct {
	pattern *regexp.Regexp
	most    int // characters
}

var (
	noncePattern = regexp.MustCompile(`\A[A-Za-z0-9_-]{16,64}\z`)
	sitePattern  = regexp.MustCompile(`\A[a-z0-9](?:[a-z0-9-]{0,30}[a-z0-9])?\z`)

	hostID       = id("hst")
	jobID        = id("job")
	leaseID      = id("lea")
	tenantID     = id("ten")
	deploymentID = id("dep")
	releaseForm  = form{regexp.MustCompile(`\A(?:0|[1-9][0-9]{0,3})(?:\.(?:0|[1-9][0-9]{0,3})){2}\z`), 14}
	digestForm   = form{regexp.MustCompile(`\A[0-9a-f]{64}\z`), 64}
	domainForm   = form{regexp.MustCompile(`\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])\z`), 253}
	planForm     = form{regexp.MustCompile(`\A[a-z0-9][a-z0-9._-]*\z`), 64}
	accountForm  = form{regexp.MustCompile(`\A[a-z][a-z0-9]*\z`), 16}
	emailForm    = form{regexp.MustCompile(`\A[A-Za-z0-9_+-]+(?:\.[A-Za-z0-9_+-]+)*@(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])\z`), 254}
	folderForm   = form{regexp.MustCompile(`\A[a-z0-9][a-z0-9-]*\z`), 63}
	reasonForm   = form{regexp.MustCompile(`(?s)\A.*\z`), 500}
)

func id(kind string) form {
	return form{regexp.MustCompile(`\A` + kind + `_[0-9a-f]{32}\z`), len(kind) + 33}
}

// IsSite says whether name may name a site.
func IsSite(name string) bool { return sitePattern.MatchString(name) }

// IsJobID says whether id is a job's, which is a file name here.
func IsJobID(id string) bool { return jobID.fits(id) }

// IsLeaseID says whether id is a lease's.
func IsLeaseID(id string) bool { return leaseID.fits(id) }

// IsDeploymentID says whether id is an install's, which is a file name here.
func IsDeploymentID(id string) bool { return deploymentID.fits(id) }

// IsDomain says whether name is a domain as a job has it.
func IsDomain(name string) bool { return domainForm.fits(name) }

// IsAccount says whether name is a cPanel account's, which is a file name here.
func IsAccount(name string) bool { return accountForm.fits(name) }

// IsFolder says whether name is a folder an install may be in.
func IsFolder(name string) bool { return folderForm.fits(name) }

// IsHostID says whether id is a host's.
func IsHostID(id string) bool { return hostID.fits(id) }

func (f form) fits(value string) bool {
	return utf8.RuneCountInString(value) <= f.most && f.pattern.MatchString(value)
}

// Job is a verified job.
type Job struct {
	ID         string
	LeaseID    string
	Attempt    int64 // 1 for the first time it is handed out
	Expires    time.Time
	Deployment string // the install it is about, for as long as there is one
	Operation  Operation

	Domain  string // provision and verify
	Version string // provision and upgrade
	SHA256  string // provision and upgrade

	// provision's own. "" for what the control plane left to the host.
	Tenant      string
	Username    string // the cPanel account's
	Email       string // the customer's, for the cPanel account
	Folder      string // where under the domain
	MigrateData bool

	NeedsMigrated bool   // verify: the data of an earlier install has to be there
	KeepRedirects bool   // suspend: tracking goes on
	Reason        string // terminate
	RetainDays    int64  // terminate: how long the data is kept
}

// NeedsRelease says whether the release's zip goes with the job.
func (j Job) NeedsRelease() bool { return j.Operation == Provision || j.Operation == Upgrade }

// OpenJob verifies an envelope. The replay check is its caller's, since it is
// what remembers.
func OpenJob(envelope, server, host string, key Key, now time.Time) (Job, error) {
	claims, err := open(envelope, TypeJob, key)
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
	if err := errors.Join(claims.match("jti", jobID, &job.ID), claims.match("lease_id", leaseID, &job.LeaseID),
		claims.match("deployment_id", deploymentID, &job.Deployment)); err != nil {
		return Job{}, err
	}
	if job.Attempt, err = claims.Int("attempt"); err != nil {
		return Job{}, err
	}
	if job.Attempt < 1 {
		return Job{}, errors.New("its attempt is not a count")
	}
	operation, err := claims.String("operation")
	if err != nil {
		return Job{}, err
	}
	job.Operation = Operation(operation)
	parameters, err := claims.Object("parameters")
	if err != nil {
		return Job{}, err
	}
	if err := claims.Rest(); err != nil {
		return Job{}, err
	}
	if err := errors.Join(job.readParameters(parameters), parameters.Rest()); err != nil {
		return Job{}, fmt.Errorf("parameters: %w", err)
	}
	return job, nil
}

func (j *Job) readParameters(p *Object) error {
	switch j.Operation {
	case Provision:
		var plan, previous string
		return errors.Join(
			p.match("tenant_id", tenantID, &j.Tenant), p.match("tracking_domain", domainForm, &j.Domain),
			p.match("plan_code", planForm, &plan),
			p.matchOrNull("cpanel_username", accountForm, &j.Username), p.matchOrNull("folder", folderForm, &j.Folder),
			p.matchOrNull("contact_email", emailForm, &j.Email), p.matchOrNull("previous_deployment_id", deploymentID, &previous),
			p.take("migrate_data", &j.MigrateData), j.readRelease(p),
		)
	case Verify:
		return errors.Join(p.match("tracking_domain", domainForm, &j.Domain), p.take("require_data_migrated", &j.NeedsMigrated))
	case Suspend:
		return p.take("keep_redirects", &j.KeepRedirects)
	case Resume, Invite:
		return nil
	case Terminate:
		err := errors.Join(p.match("reason", reasonForm, &j.Reason), p.take("retain_data_days", &j.RetainDays))
		if err == nil && (j.RetainDays < 0 || j.RetainDays > 3650) {
			err = errors.New(`"retain_data_days" is not a number of days from 0 to 3650`)
		}
		return err
	case Upgrade:
		var taken bool
		if err := errors.Join(j.readRelease(p), p.take("backup_taken", &taken)); err != nil {
			return err
		}
		if !taken {
			return errors.New("an upgrade needs a backup to have been taken")
		}
		return nil
	}
	return fmt.Errorf("%q is not an operation this agent has", string(j.Operation))
}

func (j *Job) readRelease(p *Object) error {
	release, err := p.Object("release")
	if err != nil {
		return err
	}
	return errors.Join(release.match("version", releaseForm, &j.Version), release.match("sha256", digestForm, &j.SHA256), release.Rest())
}

// match takes a required string of one form.
func (o *Object) match(key string, form form, into *string) error {
	value, err := o.String(key)
	if err != nil {
		return err
	}
	if !form.fits(value) {
		return fmt.Errorf("%q is not a %s", value, key)
	}
	*into = value
	return nil
}

// matchOrNull is match for a field the control plane may leave to the host: it
// is there, and null.
func (o *Object) matchOrNull(key string, form form, into *string) error {
	if string(o.fields[key]) == "null" {
		delete(o.fields, key)
		return nil
	}
	return o.match(key, form, into)
}

// Licence is what a host has to know of one before it hands it to an install,
// which checks the whole of it.
type Licence struct {
	Tenant     string
	Deployment string
	Domain     string
}

// licenceLongest is what Prosper202 takes (License/Entitlement).
const licenceLongest = 40 * 24 * time.Hour

// OpenLicence checks that a licence is the control plane's, and whose.
func OpenLicence(token, server string, key Key, now time.Time) (Licence, error) {
	claims, err := open(token, TypeLicence, key)
	if err != nil {
		return Licence{}, err
	}
	if issuer, err := claims.String("iss"); err != nil || issuer != server {
		return Licence{}, errors.New("its iss is not this host's")
	}
	if _, err := window(claims, now, licenceLongest); err != nil {
		return Licence{}, err
	}
	var l Licence
	err = errors.Join(claims.match("sub", tenantID, &l.Tenant), claims.match("deployment_id", deploymentID, &l.Deployment),
		claims.match("tracking_domain", domainForm, &l.Domain))
	return l, err
}

// Bundle is a licence with what an install checks it against, as the control
// plane publishes it.
type Bundle struct {
	Licence     string  `json:"entitlement"`
	KeyDocument string  `json:"key_document"`
	Revocations *string `json:"revocations"`
}
