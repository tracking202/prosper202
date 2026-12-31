package helper

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"maps"
	"net/url"
	"path/filepath"
	"slices"
	"strings"
)

// cpanel asks this server's own cPanel, as root, through the two commands it
// installs. They need no API token.
type cpanel struct {
	runner    *runner
	directory string
}

// errNoAnswer is a command that ended without saying what it did.
var errNoAnswer = errors.New("it gave no answer")

// flag is how cPanel says yes: 1, in some answers "1".
type flag bool

func (f *flag) UnmarshalJSON(data []byte) error {
	*f = string(data) == "1" || string(data) == `"1"`
	return nil
}

// whm calls WHM API 1. A call cPanel could not run at all answers without
// metadata, which reads here as a failure.
func (c cpanel) whm(ctx context.Context, into any, function string, parameters map[string]string) error {
	var answer struct {
		Data     json.RawMessage `json:"data"`
		Metadata struct {
			Result flag   `json:"result"`
			Reason string `json:"reason"`
		} `json:"metadata"`
	}
	args := append([]string{"--output=json", function}, arguments(parameters)...)
	if err := c.call(ctx, &answer, program{path: filepath.Join(c.directory, "bin/whmapi1"), args: args}); err != nil {
		return fmt.Errorf("WHM's %s: %w", function, err)
	}
	if !answer.Metadata.Result {
		return fmt.Errorf("WHM refused %s: %s", function, orSilent(answer.Metadata.Reason))
	}
	return read(answer.Data, into)
}

// uapi calls UAPI as an account. A password goes on stdin, where no process
// list shows it; `--input=json` is documented only by example, in
// https://api.docs.cpanel.net/guides/guide-to-cpanel-interface-customization-and-branding/guide-to-cpanel-interface-customization-customize-feature-groups.md
func (c cpanel) uapi(ctx context.Context, into any, account, module, function string, parameters map[string]string) error {
	p := program{path: filepath.Join(c.directory, "bin/uapi"), args: []string{"--user=" + account, "--output=json"}}
	if _, secret := parameters["password"]; secret {
		input, err := json.Marshal(parameters)
		if err != nil {
			return err
		}
		p.args, p.stdin = append(p.args, "--input=json", module, function), string(input)
	} else {
		p.args = append(append(p.args, module, function), arguments(parameters)...)
	}
	var answer struct {
		Result struct {
			Status flag            `json:"status"`
			Errors []string        `json:"errors"`
			Data   json.RawMessage `json:"data"`
		} `json:"result"`
	}
	if err := c.call(ctx, &answer, p); err != nil {
		return fmt.Errorf("cPanel's %s::%s: %w", module, function, err)
	}
	if !answer.Result.Status {
		return fmt.Errorf("cPanel refused %s::%s: %s", module, function, orSilent(strings.Join(answer.Result.Errors, " ")))
	}
	return read(answer.Result.Data, into)
}

func (c cpanel) call(ctx context.Context, into any, p program) error {
	stdout, _, code, err := c.runner.run(ctx, p)
	if err != nil {
		return fmt.Errorf("%w: %w", errNoAnswer, err)
	}
	// What it wrote instead is not repeated: a new account's answer can hold its password.
	if err := json.Unmarshal(stdout, into); err != nil {
		return fmt.Errorf("%w, and ended with status %d", errNoAnswer, code)
	}
	return nil
}

// plain undoes what needs no encoding outside a query.
var plain = strings.NewReplacer("+", "%20", "%40", "@")

// arguments are percent-encoded, as both commands take them:
// https://api.docs.cpanel.net/specifications/cpanel.openapi/user-management/mysql-set_privileges_on_database.md
func arguments(parameters map[string]string) []string {
	list := make([]string, 0, len(parameters))
	for _, name := range slices.Sorted(maps.Keys(parameters)) {
		list = append(list, name+"="+plain.Replace(url.QueryEscape(parameters[name])))
	}
	return list
}

func read(data json.RawMessage, into any) error {
	if into == nil {
		return nil
	}
	if len(data) == 0 {
		return errors.New("cPanel's answer holds no data")
	}
	return json.Unmarshal(data, into)
}

func orSilent(said string) string {
	if said = strings.TrimSpace(said); said == "" {
		return "it gave no reason"
	}
	return said
}

type account struct {
	User      string `json:"user"`
	Domain    string `json:"domain"`
	Since     int64  `json:"unix_startdate"`
	Suspended flag   `json:"suspended"`
}

// account is nil when there is none of that name.
func (c cpanel) account(ctx context.Context, name string) (*account, error) {
	var data struct {
		Accounts []account `json:"acct"`
	}
	err := c.whm(ctx, &data, "listaccts", map[string]string{"searchtype": "user", "searchmethod": "exact", "search": name})
	if err != nil {
		return nil, err
	}
	for _, each := range data.Accounts {
		if each.User == name {
			return &each, nil
		}
	}
	return nil, nil
}

// domainOwner is "" for a domain no account here has.
func (c cpanel) domainOwner(ctx context.Context, domain string) (string, error) {
	var data struct {
		User *string `json:"user"`
	}
	if err := c.whm(ctx, &data, "getdomainowner", map[string]string{"domain": domain}); err != nil || data.User == nil {
		return "", err
	}
	return *data.User, nil
}

// createAccount gives no password: cPanel makes one, and is told not to show it.
func (c cpanel) createAccount(ctx context.Context, name, domain, email, plan string) error {
	parameters := map[string]string{"username": name, "domain": domain, "showpass": "n"}
	if email != "" {
		parameters["contactemail"] = email
	}
	if plan != "" {
		parameters["plan"] = plan
	}
	return c.whm(ctx, nil, "createacct", parameters)
}

// otherDomains are what an account has besides its main one.
func (c cpanel) otherDomains(ctx context.Context, name string) ([]string, error) {
	var data struct {
		Addon  []string `json:"addon_domains"`
		Parked []string `json:"parked_domains"`
		Sub    []string `json:"sub_domains"`
	}
	err := c.uapi(ctx, &data, name, "DomainInfo", "list_domains", nil)
	return slices.Concat(data.Addon, data.Parked, data.Sub), err
}

func (c cpanel) documentRoot(ctx context.Context, name, domain string) (string, error) {
	var data struct {
		Root string `json:"documentroot"`
	}
	err := c.uapi(ctx, &data, name, "DomainInfo", "single_domain_data", map[string]string{"domain": domain})
	return strings.TrimRight(data.Root, "/"), err
}

// phpVersion is the package a domain's pages run on, such as ea-php83. Asked
// about one domain, cPanel answers with an object, or with a list of one.
func (c cpanel) phpVersion(ctx context.Context, name, domain string) (string, error) {
	type host struct {
		Version string `json:"version"`
	}
	var raw json.RawMessage
	if err := c.uapi(ctx, &raw, name, "LangPHP", "php_get_vhost_versions", map[string]string{"vhost": domain}); err != nil {
		return "", err
	}
	var one host
	if json.Unmarshal(raw, &one) == nil {
		return one.Version, nil
	}
	var list []host
	if err := json.Unmarshal(raw, &list); err != nil || len(list) != 1 {
		return "", errors.New("cPanel did not say which PHP the domain runs on")
	}
	return list[0].Version, nil
}

func (c cpanel) installedPHP(ctx context.Context) ([]string, error) {
	var data struct {
		Versions []string `json:"versions"`
	}
	err := c.whm(ctx, &data, "php_get_installed_versions", nil)
	return data.Versions, err
}

func (c cpanel) databaseServer(ctx context.Context, name string) (string, error) {
	var data struct {
		Remote flag   `json:"is_remote"`
		Host   string `json:"remote_host"`
	}
	if err := c.uapi(ctx, &data, name, "Mysql", "locate_server", nil); err != nil {
		return "", err
	}
	if !data.Remote || data.Host == "" {
		return "localhost", nil
	}
	return data.Host, nil
}

// databasePrefix is "" on a server that does not use one.
func (c cpanel) databasePrefix(ctx context.Context, name string) (string, error) {
	var data struct {
		Prefix *string `json:"prefix"`
	}
	if err := c.uapi(ctx, &data, name, "Mysql", "get_restrictions", nil); err != nil || data.Prefix == nil {
		return "", err
	}
	return *data.Prefix, nil
}

// has says which of the account's databases and users one name already names.
func (c cpanel) has(ctx context.Context, account, name string) (database, user bool, err error) {
	var databases []struct {
		Name string `json:"database"`
	}
	var users []struct {
		Name string `json:"user"`
	}
	err = errors.Join(
		c.uapi(ctx, &databases, account, "Mysql", "list_databases", nil),
		c.uapi(ctx, &users, account, "Mysql", "list_users", nil),
	)
	for _, each := range databases {
		database = database || each.Name == name
	}
	for _, each := range users {
		user = user || each.Name == name
	}
	return database, user, err
}

// dropDatabase deletes the database and the user of one name, where they are.
func (c cpanel) dropDatabase(ctx context.Context, account, name string) error {
	hasDatabase, hasUser, err := c.has(ctx, account, name)
	if err != nil {
		return err
	}
	if hasDatabase {
		err = c.uapi(ctx, nil, account, "Mysql", "delete_database", map[string]string{"name": name})
	}
	if hasUser {
		err = errors.Join(err, c.uapi(ctx, nil, account, "Mysql", "delete_user", map[string]string{"name": name}))
	}
	return err
}
