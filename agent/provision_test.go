package main

import (
	"os"
	"os/user"
	"path/filepath"
	"strings"
	"testing"
)

// Stand-ins for cPanel's two commands and the PHP it installs, answering in
// the shapes https://api.docs.cpanel.net gives. They are not cPanel. A
// function named in $C/refuse says no; one in $C/mute acts and says nothing.
const cpanelStandIn = `#!/bin/sh
C=ROOT/cp
printf '%s %s\n' "$(basename "$0")" "$*" >> ROOT/calls
arg() { for a in $args; do case "$a" in "$1="*) printf '%s' "${a#*=}";; esac; done; }
`

const whmStandIn = cpanelStandIn + `
f=$2; shift 2; args=$*
ok() { [ -e "$C/mute" ] && [ "$(cat $C/mute)" = $f ] && { rm $C/mute; exit 9; }
  printf '{"data":%s,"metadata":{"command":"%s","result":1,"reason":"OK","version":1,"output":{"raw":"PassWord: shown-by-cpanel"}}}' "$1" $f; exit 0; }
[ -e "$C/refuse" ] && [ "$(cat $C/refuse)" = $f ] && { printf '{"metadata":{"command":"%s","result":0,"reason":"no %s today","version":1}}' $f $f; exit 0; }
case $f in
listaccts) u=$(arg search); [ -e "$C/accounts/$u" ] || ok '{"acct":[]}'
  read -r d since suspended < "$C/accounts/$u"; ok "{\"acct\":[{\"user\":\"$u\",\"domain\":\"$d\",\"suspended\":$suspended,\"unix_startdate\":$since}]}";;
getdomainowner) for a in "$C"/accounts/*; do [ -e "$a" ] && read -r d _ < "$a" && [ "$d" = "$(arg domain)" ] && ok "{\"user\":\"$(basename "$a")\"}"; done; ok '{"user":null}';;
createacct) u=$(arg username); echo "$(arg domain) $(date +%s) 0" > "$C/accounts/$u"; mkdir -p "ROOT/home/$u/public_html"; ok '{"ip":"192.0.2.1"}';;
removeacct) u=$(arg username); mv "$C/accounts/$u" "$C/removed-account.$$"; chmod 0755 "ROOT/home/$u/public_html"/*; mv "ROOT/home/$u" "$C/removed-home.$$"; : > $C/databases; : > $C/users; ok '{}';;
php_get_installed_versions) ok '{"versions":["ea-php74","ea-php84","ea-php83"]}';;
php_set_vhost_versions) arg version > $C/php; ok '{}';;
esac
echo "no $f"; exit 1
`

const uapiStandIn = cpanelStandIn + `
u=${1#--user=}; shift 2; input=
[ "$1" = --input=json ] && { shift; input=$(cat); printf '%s\n' "$input" >> $C/stdin; }
f=$1::$2; shift 2; args=$*
ok() { [ -e "$C/mute" ] && [ "$(cat $C/mute)" = $f ] && { rm $C/mute; exit 9; }
  printf '{"apiversion":3,"func":"x","module":"y","result":{"status":1,"errors":null,"warnings":null,"messages":null,"metadata":{},"data":%s}}' "$1"; exit 0; }
[ -e "$C/refuse" ] && [ "$(cat $C/refuse)" = $f ] && { printf '{"result":{"status":0,"errors":["no %s today"],"data":null}}' $f; exit 0; }
list() { sed "s/.*/{\"$1\":\"&\"}/" "$C/$2" | paste -sd, -; }
drop() { grep -vx "$(arg name)" "$C/$1" > "$C/$1.new"; mv "$C/$1.new" "$C/$1"; ok null; }
case $f in
DomainInfo::single_domain_data) ok "{\"documentroot\":\"ROOT/home/$u/public_html\",\"user\":\"$u\"}";;
DomainInfo::list_domains) ok "{\"main_domain\":\"x\",\"addon_domains\":[$(cat $C/addon 2> /dev/null)],\"parked_domains\":[],\"sub_domains\":[]}";;
LangPHP::php_get_vhost_versions) ok "{\"version\":\"$(cat $C/php)\",\"vhost\":\"$(arg vhost)\"}";;
Mysql::locate_server) ok '{"is_remote":0,"remote_host":"localhost"}';;
Mysql::get_restrictions) ok '{"prefix":"cp_","max_database_name_length":64,"max_username_length":47}';;
Mysql::list_databases) ok "[$(list database databases)]";;
Mysql::list_users) ok "[$(list user users)]";;
Mysql::create_database) arg name >> $C/databases; echo >> $C/databases; ok null;;
Mysql::create_user) printf '%s\n' "$input" | sed 's/.*"name":"\([^"]*\)".*/\1/' >> $C/users; ok null;;
Mysql::set_privileges_on_database) ok null;;
Mysql::delete_database) drop databases;;
Mysql::delete_user) drop users;;
esac
echo "no $f"; exit 1
`

type cpanelBench struct {
	*bench
	me, home string
}

func newCPanelBench(t *testing.T) cpanelBench {
	t.Helper()
	b := newBench(t)
	me, err := user.Current()
	if err != nil {
		t.Fatal(err)
	}
	for path, text := range map[string]string{
		"/usr/local/cpanel/bin/whmapi1": whmStandIn, "/usr/local/cpanel/bin/uapi": uapiStandIn,
		"/opt/cpanel/ea-php83/root/usr/bin/php": phpStandIn, "/opt/cpanel/ea-php84/root/usr/bin/php": phpStandIn,
	} {
		b.write(path, strings.ReplaceAll(text, "ROOT", b.root), 0o755)
	}
	for _, path := range []string{"databases", "users", "stdin"} {
		b.write("/cp/"+path, "", 0o644)
	}
	b.write("/cp/php", "ea-php74\n", 0o644)
	c := cpanelBench{b, me.Username, b.root + "/home/" + me.Username}
	if err := os.MkdirAll(b.root+"/cp/accounts", 0o755); err != nil {
		t.Fatal(err)
	}
	b.site = c.home + "/public_html/p202"
	b.must(b.plane.PairingCode()+"\n", "pair", "--server="+b.plane.Server.URL, "--whm", "--whm-package=Small plan",
		"--php="+b.root+"/usr/bin/php", "--database-client="+b.root+"/usr/bin/mysql")
	return c
}

const shop = "shop.example"

func (c cpanelBench) wanted(extra map[string]any) map[string]any {
	return c.bench.wanted(with(map[string]any{
		"tracking_domain": shop, "cpanel_username": c.me, "contact_email": "owner+x@shop.example", "folder": "p202",
	}, extra))
}

func (c cpanelBench) provision(extra map[string]any) map[string]any {
	c.t.Helper()
	return c.do("provision", c.wanted(extra))
}

func (c cpanelBench) read(path string) string {
	c.t.Helper()
	data, err := os.ReadFile(c.root + path)
	if err != nil && !os.IsNotExist(err) {
		c.t.Fatal(err)
	}
	return string(data)
}

// left is everything a job could have made.
func (c cpanelBench) left() string {
	c.t.Helper()
	var left []string
	for _, pattern := range []string{"/cp/accounts/*", "/home/*/public_html/*", "/var/lib/p202-agent-helper/installs/*.json", "/var/lib/p202-agent-helper/work/*"} {
		found, err := filepath.Glob(c.root + pattern)
		if err != nil {
			c.t.Fatal(err)
		}
		left = append(left, found...)
	}
	return strings.Join(left, " ") + strings.TrimSpace(c.read("/cp/databases")+c.read("/cp/users"))
}

const claimStart = "https://shop.example/p202/202-config/claim.php#code=p202own_"

func TestAProvisionJobMakesAnAccountAndEndsWithAClaimLink(t *testing.T) {
	c := newCPanelBench(t)
	first := evidence(t, c.provision(nil))
	link, _ := first["claim_url"].(string)
	if !strings.HasPrefix(link, claimStart) || first["owned"] != false || first["cpanel_username"] != c.me || first["url"] != "https://shop.example/p202" {
		t.Fatalf("%v", first)
	}
	calls := c.since()
	if !strings.Contains(calls, "whmapi1 --output=json createacct contactemail=owner%2Bx@shop.example domain=shop.example plan=Small%20plan showpass=n username="+c.me+"\n") {
		t.Errorf("how the account was asked for: %s", calls)
	}
	password := strings.TrimSpace(c.read("/pass"))
	if len(password) < 32 || !strings.Contains(c.read("/cp/stdin"), password) || strings.Contains(calls, password) {
		t.Errorf("the password's way: %q in %s", password, calls)
	}
	if strings.TrimSpace(c.read("/cp/php")) != "ea-php83" || !strings.Contains(calls, "php uid=") {
		t.Errorf("PHP: %q", c.read("/cp/php"))
	}
	kept := c.read("/var/lib/p202-agent-helper/installs/" + deployment + ".json")
	logs := c.read("/var/lib/p202-agent-helper/audit.log") + c.read("/var/lib/p202-agent/audit.log")
	for name, text := range map[string]string{"the note": kept, "a log": logs} {
		if strings.Contains(text, password) || strings.Contains(text, "p202own_") || strings.Contains(text, "PassWord") {
			t.Errorf("%s holds a secret: %s", name, text)
		}
	}
	if !strings.Contains(logs, "made the account "+c.me) {
		t.Errorf("the log does not say an account was made: %s", logs)
	}

	before := c.left()
	again := evidence(t, c.provision(nil))
	if other, _ := again["claim_url"].(string); !strings.HasPrefix(other, claimStart) || other == link || c.left() != before {
		t.Errorf("a repeat: %v %s", again, c.left())
	}
	for _, line := range strings.Split(strings.TrimSpace(c.since()), "\n") {
		if !strings.Contains(line, "listaccts") && !strings.Contains(line, "p202-install preflight") &&
			!strings.HasSuffix(line, "p202-install install --url=https://shop.example/p202 --tenant-id="+tenant+" --deployment-id="+deployment+" --json") &&
			!strings.Contains(line, "p202-install cron --cron-wait=0") {
			t.Errorf("a repeat ran %s", line)
		}
	}
	failedWith(t, c.provision(map[string]any{"folder": "other"}), "asked for before with another")

	evidence(t, c.do("verify", map[string]any{"tracking_domain": shop, "require_data_migrated": false}))
	c.write("/cp/accounts/"+c.me, "shop.example 1 0\n", 0o644)
	failedWith(t, c.do("invite", map[string]any{}), "is gone")
	failedWith(t, c.provision(nil), "is gone")
}

// The control plane may leave the account's name, the folder and the address to the host.
func TestAnAccountIsNamedAfterItsDeployment(t *testing.T) {
	c := newCPanelBench(t)
	failedWith(t, c.provision(map[string]any{"cpanel_username": nil, "folder": nil, "contact_email": nil}), "")
	calls := c.since()
	if !strings.Contains(calls, "createacct domain=shop.example plan=Small%20plan showpass=n username=pccccccc\n") {
		t.Errorf("%s", calls)
	}
}

func TestEndingAnInstallInCPanelDeletesWhatWasMade(t *testing.T) {
	ends := func(c cpanelBench, days int) {
		c.t.Helper()
		succeeded(c.t, c.do("terminate", map[string]any{"reason": "partner_request", "retain_data_days": days}))
	}
	t.Run("the account made for it", func(t *testing.T) {
		c := newCPanelBench(t)
		evidence(t, c.provision(nil))
		ends(c, 30)
		if c.mode() != 0o700 || c.read("/cp/databases") == "" || !exists(c.root+"/cp/accounts/"+c.me) {
			t.Fatal("it was not only stopped")
		}
		c.note(func(n map[string]any) { n["due"] = 1 })
		c.hour()
		if left := c.left(); left != "" {
			t.Errorf("left: %s", left)
		}
	})
	theirs := func(c cpanelBench) {
		c.t.Helper()
		if !exists(c.home+"/public_html/index.html") || exists(c.site) || strings.TrimSpace(c.read("/cp/databases")+c.read("/cp/users")) != "" ||
			!exists(c.root+"/cp/accounts/"+c.me) || strings.Contains(c.read("/calls"), "removeacct") {
			c.t.Errorf("left: %s", c.left())
		}
	}
	t.Run("in an account that was there", func(t *testing.T) {
		c := newCPanelBench(t)
		c.write("/cp/accounts/"+c.me, "shop.example 1000 0\n", 0o644)
		c.write("/home/"+c.me+"/public_html/index.html", "theirs", 0o644)
		c.write("/cp/php", "ea-php84\n", 0o644)
		evidence(t, c.provision(nil))
		ends(c, 0)
		theirs(c)
	})
	t.Run("in an account that has another site by now", func(t *testing.T) {
		c := newCPanelBench(t)
		evidence(t, c.provision(nil))
		c.write("/home/"+c.me+"/public_html/index.html", "theirs", 0o644)
		c.write("/cp/addon", `"blog.example"`, 0o644)
		ends(c, 0)
		theirs(c)
	})
	t.Run("an account that is gone", func(t *testing.T) {
		c := newCPanelBench(t)
		evidence(t, c.provision(nil))
		c.write("/cp/accounts/"+c.me, "shop.example 1 0\n", 0o644)
		c.since()
		ends(c, 0)
		if ran := c.since(); strings.Contains(ran, "remove") || strings.Contains(ran, "delete") || c.mode() != 0o755 {
			t.Errorf("the next account of that name was touched: %s", ran)
		}
	})
	t.Run("an account the host suspended", func(t *testing.T) {
		c := newCPanelBench(t)
		evidence(t, c.provision(nil))
		c.write("/cp/accounts/"+c.me, strings.Replace(c.read("/cp/accounts/"+c.me), " 0\n", " 1\n", 1), 0o644)
		failedWith(t, c.do("resume", map[string]any{}), "is suspended")
		succeeded(t, c.do("suspend", map[string]any{"keep_redirects": false}))
		ends(c, 0)
		if left := c.left(); left != "" {
			t.Errorf("left: %s", left)
		}
	})
	t.Run("one that was never made", func(t *testing.T) {
		c := newCPanelBench(t)
		c.write("/cp/mute", "createacct\n", 0o644)
		failedWith(t, c.provision(nil), "the next try goes on from it")
		ends(c, 0)
		if left := c.left(); left != "" {
			t.Errorf("left: %s", left)
		}
	})
}

func TestAFailedProvisionLeavesNothing(t *testing.T) {
	c := newCPanelBench(t)
	for _, step := range []string{
		"createacct", "LangPHP::php_get_vhost_versions", "php_get_installed_versions", "php_set_vhost_versions",
		"DomainInfo::single_domain_data", "preflight", "Mysql::locate_server", "Mysql::get_restrictions", "Mysql::list_users",
		"Mysql::create_database", "Mysql::create_user", "Mysql::set_privileges_on_database", "install", "cron",
	} {
		c.write("/cp/refuse", step+"\n", 0o644)
		c.write("/cp/php", "ea-php74\n", 0o644)
		result := c.provision(nil)
		failedWith(t, result, ". Nothing was left behind")
		if left := c.left(); left != "" {
			t.Errorf("%s failed and left %s", step, left)
		}
	}

	// In an account that was there, only what the job made goes.
	c.write("/cp/accounts/"+c.me, "shop.example 1000 0\n", 0o644)
	c.write("/home/"+c.me+"/public_html/index.html", "theirs", 0o644)
	c.write("/cp/php", "ea-php84\n", 0o644)
	before := c.left()
	for _, step := range []string{"preflight", "Mysql::create_user", "Mysql::set_privileges_on_database", "install", "cron"} {
		c.write("/cp/refuse", step+"\n", 0o644)
		failedWith(t, c.provision(nil), ". Nothing was left behind")
		if left := c.left(); left != before {
			t.Errorf("%s failed and left %s, not %s", step, left, before)
		}
	}
	if !strings.Contains(c.read("/calls"), "removeacct username="+c.me+"\n") {
		t.Error("the stand-in never removed an account, so the first half proved nothing")
	}
	c.write("/cp/refuse", "none\n", 0o644)
	if done := evidence(t, c.provision(nil)); !strings.HasPrefix(done["claim_url"].(string), claimStart) {
		t.Errorf("in the account that was there: %v", done)
	}
	if c.read("/home/"+c.me+"/public_html/index.html") != "theirs" {
		t.Error("the account's own page is gone")
	}
}

// What cannot be taken back is said, and the next job goes on from it.
func TestAProvisionCutShortIsFinishedByTheNext(t *testing.T) {
	for _, step := range []string{"createacct", "cron"} {
		t.Run(step, func(t *testing.T) {
			c := newCPanelBench(t)
			c.write("/cp/mute", step+"\n", 0o644)
			result := c.provision(nil)
			failedWith(t, result, "the next try goes on from it")
			if result["retryable"] != true || c.left() == "" {
				t.Errorf("%v, left: %s", result, c.left())
			}
			failedWith(t, c.do("invite", map[string]any{}), "was not finished")
			done := evidence(t, c.provision(nil))
			if link, _ := done["claim_url"].(string); !strings.HasPrefix(link, claimStart) {
				t.Errorf("%v", done)
			}
			for _, function := range []string{" createacct ", "Mysql create_database ", "p202-bootstrap --zip"} {
				if n := strings.Count(c.read("/calls"), function); n != 1 {
					t.Errorf("%s ran %d times", function, n)
				}
			}
		})
	}
	t.Run("a link to another site", func(t *testing.T) {
		c := newCPanelBench(t)
		path := "/opt/cpanel/ea-php83/root/usr/bin/php"
		c.write(path, strings.ReplaceAll(c.read(path), "$url/202-config", "https://elsewhere.example/202-config"), 0o755)
		failedWith(t, c.provision(nil), "gave no claim link for this site. Nothing was left behind")
	})
	t.Run("an account that will not go", func(t *testing.T) {
		c := newCPanelBench(t)
		c.write("/opt/cpanel/ea-php83/root/usr/bin/php", "#!/bin/sh\necho removeacct > "+c.root+"/cp/refuse\nexit 1\n", 0o755)
		failedWith(t, c.provision(nil), "Not removed again: the cPanel account")
	})
}

func TestAnotherCustomersAccountIsNotUsed(t *testing.T) {
	c := newCPanelBench(t)
	for name, given := range map[string]struct{ account, line, says string }{
		"the domain is another's":       {"neighbour", "shop.example 1000 0", "the domain belongs to another account here"},
		"the username is another's":     {c.me, "neighbour.example 1000 0", "the domain is not one of its own"},
		"the account is suspended":      {c.me, "shop.example 1000 1", "is suspended"},
		"the account's PHP is too old":  {c.me, "shop.example 1000 0", "change it in MultiPHP Manager"},
		"the folder is there already":   {c.me, "shop.example 1000 0", "name another"},
		"the document root is a link":   {c.me, "shop.example 1000 0", "not a directory of the account's own"},
		"a PHP that is not cPanel's":    {c.me, "shop.example 1000 0", "Prosper202 needs"},
		"a document root that is empty": {c.me, "shop.example 1000 0", "document root"},
	} {
		t.Run(name, func(t *testing.T) {
			path := c.root + "/cp/accounts/" + given.account
			page := c.home + "/public_html"
			c.write("/cp/accounts/"+given.account, given.line+"\n", 0o644)
			c.write("/cp/php", "ea-php83\n", 0o644)
			c.write("/home/"+c.me+"/public_html/index.html", "theirs", 0o644)
			undo := func(do func() error) {
				t.Helper()
				if err := do(); err != nil {
					t.Fatal(err)
				}
			}
			switch name {
			case "the account's PHP is too old":
				c.write("/cp/php", "ea-php82\n", 0o644)
			case "a PHP that is not cPanel's":
				c.write("/cp/php", "../../ea-php83\n", 0o644)
			case "the folder is there already":
				c.write("/home/"+c.me+"/public_html/p202/theirs", "x", 0o644)
				defer undo(func() error { return os.Rename(page+"/p202", c.root+"/cp/moved") })
			case "the document root is a link":
				undo(func() error { return os.Rename(page, c.root+"/elsewhere") })
				undo(func() error { return os.Symlink(c.root+"/elsewhere", page) })
				defer undo(func() error { return os.Rename(c.root+"/elsewhere", page) })
				defer undo(func() error { return os.Remove(page) })
			case "a document root that is empty":
				whole := c.read("/usr/local/cpanel/bin/uapi")
				c.write("/usr/local/cpanel/bin/uapi", strings.ReplaceAll(whole, c.root+"/home/$u/public_html", ""), 0o755)
				defer c.write("/usr/local/cpanel/bin/uapi", whole, 0o755)
			}
			before := c.left()
			failedWith(t, c.provision(nil), given.says)
			if left := c.left(); left != before {
				t.Errorf("it changed %s to %s", before, left)
			}
			undo(func() error { return os.Remove(path) })
		})
	}
	for _, function := range []string{"createacct", "removeacct", "php_set_vhost", "Mysql", "delete", "php uid="} {
		if strings.Contains(c.read("/calls"), function) {
			t.Errorf("%s was run", function)
		}
	}
}
