"""Valid rows for a release's own schema: the same rows for the same size, seed and time.

Written straight into the tables, as the release's own pages leave them,
because a hundred thousand clicks through an installer's pages take hours.
Every column named here exists in every origin but the ones `since` marks.
"""
import random

CAMPAIGNS, ACCOUNTS, KEYWORDS, ADDRESSES = 12, 8, 500, 4000
WEEKS = 20
WEEK = 7 * 86400
BATCH = 1000
# First public id of the trackers the traffic is sent to; one per campaign.
TRACKER = 7000
OFFER = "https://offer.example/land?sub=[[subid]]"


def parts(version):
    return tuple(int(n) for n in version.split("."))


def quote(value):
    if value is None:
        return "NULL"
    if isinstance(value, (int, float)):
        return str(value)
    return "'" + str(value).replace("\\", "\\\\").replace("'", "''") + "'"


class Writer:
    """Rows into multi-row INSERTs, a table's columns checked against the live schema."""

    def __init__(self, out, schema):
        self.out, self.schema, self.rows, self.counts = out, schema, {}, {}

    def row(self, table, **values):
        key = (table, tuple(values))
        if key not in self.rows:
            unknown = [c for c in values if c not in self.schema.get(table, {})]
            if unknown:
                raise KeyError(f"{table} has no column {', '.join(unknown)} in this release")
            self.rows[key] = []
        self.rows[key].append("(" + ",".join(map(quote, values.values())) + ")")
        self.counts[table] = self.counts.get(table, 0) + 1
        if len(self.rows[key]) >= BATCH:
            self.flush(key)

    def flush(self, key=None):
        for table, columns in [key] if key else list(self.rows):
            rows = self.rows[(table, columns)]
            if rows:
                self.out.write((f"INSERT INTO `{table}` (`" + "`,`".join(columns) + "`) VALUES\n" + ",\n".join(rows) + ";\n").encode())
                self.rows[(table, columns)] = []


def payout(campaign):
    return 5 + campaign


def foreign(campaign):
    """Whether the campaign is paid in another currency than the account's."""
    return campaign % 6 == 0


def conversion_kinds(version):
    """What networks sent: ids in every case, repeats, none. From 1.9.61 on a repeat is no second row."""
    kinds = ["id"] * 16 + ["upper", "none", "none"]
    return kinds + (["repeat"] if parts(version) < (1, 9, 61) else ["id"])


def rows(writer, version, clicks, now, seed=202):
    rng = random.Random(seed)
    v = parts(version)
    start = now - WEEKS * WEEK
    put = writer.row
    put("202_aff_networks", aff_network_id=1, user_id=1, aff_network_name="Network one", aff_network_time=start)
    put("202_aff_networks", aff_network_id=2, user_id=1, aff_network_name="Réseau deux", aff_network_time=start)
    for n in range(1, 3):
        put("202_ppc_networks", ppc_network_id=n, user_id=1, ppc_network_name=f"Source {n}", ppc_network_time=start)
        put("202_ppc_network_variables", ppc_variable_id=n, ppc_network_id=n, name="Placement", parameter="placement", placeholder="{placement}")
    for n in range(1, ACCOUNTS + 1):
        put("202_ppc_accounts", ppc_account_id=n, user_id=1, ppc_network_id=1 + n % 2, ppc_account_name=f"Account {n}", ppc_account_time=start)
    for n in range(1, CAMPAIGNS + 1):
        put("202_aff_campaigns", aff_campaign_id=n, aff_campaign_id_public=3000 + n, user_id=1, aff_network_id=1 + n % 2,
            aff_campaign_name=f"Campaign {n}", aff_campaign_url=OFFER, aff_campaign_payout=payout(n), aff_campaign_time=start,
            aff_campaign_currency="EUR" if foreign(n) else "USD", aff_campaign_foreign_payout=round(payout(n) / 1.1, 2) if foreign(n) else 0)
        put("202_landing_pages", landing_page_id=n, user_id=1, landing_page_id_public=4000 + n, aff_campaign_id=n,
            landing_page_nickname=f"Page {n}", landing_page_url=("http" if n % 3 == 0 else "https") + f"://pages.example/{n}", landing_page_time=start)
        put("202_text_ads", text_ad_id=n, user_id=1, aff_campaign_id=n, landing_page_id=0, text_ad_name=f"Ad {n}", text_ad_headline="Headline",
            text_ad_description="It's an ad", text_ad_display_url="pages.example", text_ad_time=start)
        put("202_trackers", tracker_id=n, user_id=1, tracker_id_public=TRACKER + n, aff_campaign_id=n, text_ad_id=n,
            ppc_account_id=1 + n % ACCOUNTS, landing_page_id=0, click_cpc=0.25, click_cloaking=-1, tracker_time=start)
    put("202_rotators", id=1, public_id=5001, user_id=1, name="By country", default_url="", default_campaign=1)
    for n, countries in enumerate(("United States(US), Canada(CA)", "Germany(DE)"), 1):
        put("202_rotator_rules", id=n, rotator_id=1, rule_name=f"Rule {n}", splittest=0, status=1)
        put("202_rotator_rules_criteria", id=n, rotator_id=1, rule_id=n, type="country", statement="is", value=countries)
        put("202_rotator_rules_redirects", id=n, rule_id=n, redirect_campaign=n + 1, weight="0", name=f"Redirect {n}")
    for n in range(1, KEYWORDS + 1):
        put("202_keywords", keyword_id=n, keyword=f"keyword {n}" + (" café" if n % 50 == 0 else ""))
        for c in ("c1", "c2"):
            put(f"202_tracking_{c}", **{f"{c}_id": n, c: f"{c} value {n}"})
    for n in range(1, ADDRESSES + 1):
        put("202_ips", ip_id=n, ip_address=f"198.{18 + n // 65536}.{n // 256 % 256}.{n % 256}")
    for n, (code, name) in enumerate((("US", "United States"), ("DE", "Germany"), ("CA", "Canada")), 1):
        put("202_locations_country", country_id=n, country_code=code, country_name=name)
        put("202_locations_region", region_id=n, main_country_id=n, region_name=f"Region {n}")
        put("202_locations_city", city_id=n, main_country_id=n, city_name=f"City {n}")
    for n in range(1, 4):
        put("202_browsers", browser_id=n, browser_name=f"Browser {n}")
        put("202_platforms", platform_id=n, platform_name=f"Platform {n}")
        put("202_device_models", device_id=n, device_name=f"Device {n}", device_type=1)
    for n in range(1, 21):
        put("202_site_domains", site_domain_id=n, site_domain_host=f"site{n}.example")
        put("202_site_urls", site_url_id=n, site_domain_id=n, site_url_address=f"https://site{n}.example/a?b=c&d=é")

    kinds = conversion_kinds(version)
    conversions = 0
    for click in range(1, clicks + 1):
        # A day's clicks come in clusters, and ids are in time order, as live ones nearly are.
        at = start + int((click - 1 + rng.random()) * WEEKS * WEEK / clicks)
        campaign, keyword, address = rng.randint(1, CAMPAIGNS), rng.randint(1, KEYWORDS), rng.randint(1, ADDRESSES)
        account, place, device, page = 1 + campaign % ACCOUNTS, rng.randint(1, 3), rng.randint(1, 3), rng.randint(1, 20)
        cpc, lead, filtered, c2 = 0.25, int(rng.random() < 0.1), int(rng.random() < 0.02), rng.randint(1, KEYWORDS)
        paid = payout(campaign)
        put("202_clicks_counter", click_id=click)
        put("202_clicks", click_id=click, user_id=1, aff_campaign_id=campaign, landing_page_id=0, ppc_account_id=account, click_cpc=cpc,
            click_payout=paid, click_lead=lead, click_filtered=filtered, click_time=at)
        put("202_clicks_advance", click_id=click, text_ad_id=campaign, keyword_id=keyword, ip_id=address, country_id=place, region_id=place,
            city_id=place, platform_id=device, browser_id=device, device_id=device)
        put("202_clicks_record", click_id=click, click_id_public=rng.randint(1, 9) * 10 ** 12 + click, click_in=1, click_out=1)
        put("202_clicks_site", click_id=click, click_referer_site_url_id=page, click_outbound_site_url_id=page, click_redirect_site_url_id=page)
        put("202_clicks_tracking", click_id=click, c1_id=keyword, c2_id=c2, c3_id=0, c4_id=0)
        put("202_clicks_variable", click_id=click, variable_set_id=0)
        put("202_google", click_id=click, gclid=f"gclid{click}" if click % 4 == 0 else "", utm_source_id=0, utm_medium_id=0,
            utm_campaign_id=0, utm_term_id=0, utm_content_id=0)
        put("202_dataengine", user_id=1, click_id=click, click_time=at, ppc_network_id=1 + account % 2, ppc_account_id=account,
            aff_network_id=1 + campaign % 2, aff_campaign_id=campaign, landing_page_id=0, keyword_id=keyword, text_ad_id=campaign,
            click_referer_site_url_id=page, country_id=place, region_id=place, city_id=place, browser_id=device, device_id=device,
            platform_id=device, ip_id=address, c1_id=keyword, c2_id=c2, click_lead=lead, click_filtered=filtered, clicks=1,
            click_out=1, leads=lead, payout=paid, income=paid * lead, cost=cpc)
        if at >= now - 86400:
            put("202_clicks_spy", click_id=click, user_id=1, aff_campaign_id=campaign, ppc_account_id=account, click_cpc=cpc,
                click_payout=paid, click_lead=lead, click_filtered=filtered, click_time=at)
        if not lead:
            continue
        kind = rng.choice(kinds)
        ids = {"id": [f"order-{click}"], "upper": [f"ORDER-{click}"], "none": [None], "repeat": [f"order-{click}"] * 2}[kind]
        for transaction in ids:
            conversions += 1
            record = dict(conv_id=conversions, click_id=click, transaction_id=transaction, campaign_id=campaign, click_payout=paid, user_id=1,
                          click_time=at, conv_time=at + 3600, time_difference="0 days, 1 hours, 0 min and 0 sec",
                          ip=f"198.{18 + address // 65536}.{address // 256 % 256}.{address % 256}", pixel_type=2, user_agent="Mozilla/5.0 (seed)")
            if v >= (1, 9, 61):
                # Conversion\Ledger\DedupeKey: an id's key is the id, a sale without one is its own row's.
                record["dedupe_key"] = f"tx:{transaction}" if transaction is not None else f"row:{conversions}"
            put("202_conversion_logs", **record)
    writer.flush()
    return writer.counts


def seed(server, database, version, clicks, now):
    """Fill an installed database; the rows per table."""
    pipe = server.pipe(database)
    writer = Writer(pipe.stdin, server.columns(database))
    # One commit: a commit per thousand rows takes longer than the rows.
    pipe.stdin.write(b"SET autocommit=0;SET sql_mode='STRICT_ALL_TABLES';\n")
    try:
        counts = rows(writer, version, clicks, now)
        pipe.stdin.write(b"COMMIT;\n")
    except BrokenPipeError:
        counts = {}
    finally:
        error = pipe.communicate()[1].decode().strip()
    if pipe.returncode != 0:
        raise RuntimeError(f"the {version} rows were refused: {error[-500:]}")
    return counts
