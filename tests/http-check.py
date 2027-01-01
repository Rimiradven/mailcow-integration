#!/usr/bin/env python3
import json
import os
import secrets
import subprocess
import sys
import tarfile
import xml.etree.ElementTree as ET
from base64 import b64decode, urlsafe_b64encode
from hashlib import sha256
from html.parser import HTMLParser
from pathlib import Path
from urllib.parse import parse_qs, urlencode, urlsplit

container, fixture_ip, api_key, admin_password, user_password, oidc_client, oidc_secret = sys.argv[1:]
origin = "https://localhost"
base = origin + "/index.php"
check_path = "/apps/mailcow_integration/admin/connection/check"
save_path = "/apps/mailcow_integration/admin/connection"
settings_path = "/settings/admin/mailcow-integration"
webmail_path = "/apps/mailcow_integration/admin/webmail"
report_path = "/apps/mailcow_integration/admin/report/"
sso_path = "/apps/mailcow_integration/admin/sso"
userinfo_path = "/apps/mailcow_integration/oidc/userinfo"
enrollment_path = "/apps/mailcow_integration/admin/enrollment"
clients_path = "/apps/mailcow_integration/admin/clients"
mailcow_redirect = "https://mailcow.test:8443/"


class FormToken(HTMLParser):
    def __init__(self):
        super().__init__()
        self.form_token = ""
        self.page_token = ""
        self.navigation = []
        self.links = []
        self.endpoints = {}
        self.endpoint = None

    def handle_starttag(self, tag, details):
        attrs = dict(details)
        if tag == "input" and attrs.get("name") == "requesttoken":
            self.form_token = attrs.get("value", "")
        if tag == "input" and attrs.get("id") == "initial-state-core-apps":
            self.navigation = json.loads(b64decode(attrs["value"]))
        if tag == "a" and attrs.get("href"):
            self.links.append(attrs["href"])
        if tag == "code" and attrs.get("id") in ("mailcow-authorize-url", "mailcow-token-url", "mailcow-userinfo-url"):
            self.endpoint = attrs["id"][8:].replace("-", "_")
        self.page_token = attrs.get("data-requesttoken", self.page_token)

    def handle_data(self, data):
        if self.endpoint:
            self.endpoints[self.endpoint] = data

    def handle_endtag(self, tag):
        if tag == "code":
            self.endpoint = None


def request(path, *args, account="admin", with_location=False, timeout=15):
    jar = f"/tmp/mailcow-product-{account}.cookies"
    command = [
        "docker", "exec", container, "curl", "-sS", "--max-time", str(timeout),
        "-b", jar, "-c", jar, "-w", "\n%{http_code}\t%{redirect_url}", *args,
        (origin if path.startswith("/ocs/") else base) + path,
    ]
    response = subprocess.run(command, capture_output=True, text=True)
    if response.returncode:
        raise RuntimeError(f"HTTP request to {path} failed with curl exit {response.returncode}")
    body, result = response.stdout.rsplit("\n", 1)
    status, location = result.split("\t", 1)
    if with_location == "full":
        return int(status), body, location
    return (int(status), body, urlsplit(location).path) if with_location else (int(status), body)


def login(name, password, account="admin"):
    code, html = request("/login", account=account)
    assert code == 200, f"Login page returned HTTP {code}"
    parser = FormToken()
    parser.feed(html)
    assert parser.form_token or parser.page_token, "Login CSRF token missing"
    options = [
        "-H", "Origin: " + origin,
        "--data-urlencode", "user=" + name, "--data-urlencode", "password=" + password,
        "--data-urlencode", "requesttoken=" + (parser.form_token or parser.page_token),
    ]
    code, _, location = request("/login", *options, account=account, with_location=True, timeout=45)
    assert code in (302, 303) and '/login' not in location, f"Login returned HTTP {code} to {location}"


def post(path, payload, token="", account="admin"):
    args = ["-H", "Origin: " + origin, "-H", "Content-Type: application/json", "-H", "Accept: application/json"]
    if token:
        args += ["-H", "requesttoken: " + token]
    return request(path, *args, "--data-binary", json.dumps(payload), account=account)


login("mailcow-lab-admin", admin_password)
code, _ = request("/settings/admin/overview")
assert code == 200, f"Built-in admin settings returned HTTP {code}"
code, html = request(settings_path)
assert code == 200 and 'id="mailcow-connection-form"' in html, f"Settings form missing, HTTP {code}"
if not os.environ.get("LAB_UPGRADE_FROM_ARCHIVE"):
    assert 'id="mailcow-guide-api"' in html and "https://mail.example.org/admin" in html
parser = FormToken()
parser.feed(html)
token = parser.page_token or parser.form_token
assert token, "Settings CSRF token missing"

valid = {
    "url": "https://mailcow.test:8443", "domain": "example.org",
    "privateIp": fixture_ip, "apiKey": api_key,
}

for label, path, payload, expected in [
    ("API verifies a private TLS server", check_path, valid, "The API is reachable"),
    ("save verified connection", save_path, valid, "Connection saved."),
    ("reuse saved key on the same origin and pin", check_path, {**valid, "apiKey": ""}, "The API is reachable"),
    ("reject reuse on a different origin", check_path, {**valid, "apiKey": "", "url": "https://other.test:8443"}, "Enter an API key"),
    ("reject reuse at changed pin", check_path, {**valid, "apiKey": "", "privateIp": "192.168.251.251"}, "Enter an API key"),
    ("invalid key rejected", save_path, {**valid, "apiKey": "invalid-key-for-the-fixture"}, "Mailcow rejected"),
    ("previous key preserved after failed save", check_path, {**valid, "apiKey": ""}, "The API is reachable"),
    ("disabled domain", check_path, {**valid, "domain": "inactive.example.org"}, "domain is disabled"),
    ("missing domain", check_path, {**valid, "domain": "absent.example.org"}, "domain was not found"),
    ("redirect rejected", check_path, {**valid, "domain": "redirect.example.org"}, "did not return a valid"),
    ("oversized reply rejected", check_path, {**valid, "domain": "large.example.org"}, "did not return a valid"),
    ("API service unavailable", check_path, {**valid, "domain": "unavailable.example.org"}, "temporarily unavailable"),
    ("TLS hostname mismatch", check_path, {**valid, "url": "https://other.test:8443"}, "TLS connection could not be verified"),
    ("private DNS requires an explicit IP", check_path, {**valid, "privateIp": ""}, "Specify its private IP"),
    ("metadata address rejected", check_path, {**valid, "privateIp": "169.254.169.254"}, "address from a private network"),
]:
    code, body = post(path, payload, token)
    response = json.loads(body)
    message = response["message"]
    expected_code = 200 if expected in ("The API is reachable", "Connection saved.") else 400
    assert code == expected_code and expected in message, f"{label} failed, HTTP {code}: {message}"
    if expected_code == 400 and not os.environ.get("LAB_UPGRADE_FROM_ARCHIVE"):
        assert response["hint"] and api_key not in body
        if label == "invalid key rejected":
            assert "source IP" in response["hint"] and payload["apiKey"] not in body
        if label == "TLS hostname mismatch":
            assert "full certificate chain" in response["hint"]
    elif expected_code == 200:
        assert not response.get("hint")
    print("PASS", label)

code, body = request(settings_path)
assert code == 200 and api_key not in body and "API key saved" in body, "Saved key is not masked"
print("PASS saved secret omitted from the settings page")

code, _ = post(check_path, valid)
assert code in (403, 412), f"POST without CSRF token returned HTTP {code}"
print("PASS CSRF enforcement")

for path in (check_path, save_path):
    code, _ = post(path, valid, account="anonymous")
    assert code in (401, 403), f"Anonymous POST returned HTTP {code}"
print("PASS anonymous requests rejected")

login("mailcow-lab-user", user_password, account="user")
code, page = request("/settings/user", account="user")
assert code == 200, f"User settings returned HTTP {code}"
parser = FormToken()
parser.feed(page)
assert parser.page_token or parser.form_token, "User session CSRF token missing"
code, _ = post(check_path, valid, parser.page_token or parser.form_token, account="user")
assert code == 403, f"Non-admin POST returned HTTP {code}"
print("PASS administrator authorization")


def occ_result(*args, password=None, stdin=None):
    command = ["docker", "exec", "-i", "-u", "www-data", "-w", "/var/www/html", container]
    if password is None:
        command += ["php", "occ", *args]
    else:
        command += ["sh", "-ec", 'IFS= read -r OC_PASS; export OC_PASS; php occ "$@"', "--", *args]
    return subprocess.run(command, input=password if password is not None else stdin, text=True, capture_output=True)


def occ(*args, password=None, stdin=None):
    result = occ_result(*args, password=password, stdin=stdin)
    if result.returncode:
        raise RuntimeError(f"occ {args[0]} failed: {result.stderr[-1000:]}")
    return result.stdout


def add_user(name, password=None):
    password = password or "L4b!" + secrets.token_hex(24)
    occ("user:add", "--password-from-env", name, password=password + "\n")


def get_report(mailbox, expected, hint=None):
    key = sha256(mailbox.encode()).hexdigest()
    status, body = post(report_path + key, {}, token)
    assert status == 200 and json.loads(body)["status"] == expected, f"Report for {mailbox}: HTTP {status}, {body[:200]}"
    if hint is not None:
        advice = json.loads(body)["hint"]
        assert (hint in advice if hint else not advice), f"Unexpected hint for {mailbox}: {advice}"


def fixture_request(path, payload=None):
    command = [
        "docker", "exec", container, "curl", "-fsS", "--max-time", "8",
        "--resolve", f"mailcow.test:8443:{fixture_ip}", "-H", f"X-API-Key: {api_key}",
    ]
    if payload is not None:
        command += ["--data", json.dumps(payload)]
    result = subprocess.run([*command, "https://mailcow.test:8443" + path], capture_output=True, text=True)
    if result.returncode:
        raise RuntimeError(f"Fixture request returned curl exit {result.returncode}")
    return json.loads(result.stdout)


def webmail_link(html):
    page_data = FormToken()
    page_data.feed(html)
    return next((entry["href"] for entry in page_data.navigation if entry["id"] == "mailcow_webmail"), None)


def run_retry():
    retry_code = r'''
    require "lib/base.php";
    $job = \OCA\MailcowIntegration\BackgroundJob\RetryMailboxes::class;
    if (!\OCP\Server::get(\OCP\BackgroundJob\IJobList::class)->has($job, null)) {
        exit(11);
    }
    $db = \OCP\Server::get(\OCP\IDBConnection::class);
    $db->executeStatement("UPDATE *PREFIX*mailcow_accounts SET due = 1 WHERE due > 0");
    $jobList = \OCP\Server::get(\OCP\BackgroundJob\IJobList::class);
    foreach ($jobList->getJobsIterator($job, 1, 0) as $instance) {
        $instance->setLastRun(0);
        $instance->start($jobList);
    }
    '''
    result = subprocess.run(
        ["docker", "exec", "-u", "www-data", "-w", "/var/www/html", container, "php", "-r", retry_code],
        capture_output=True, text=True,
    )
    assert result.returncode == 0, f"Retry test returned {result.returncode}: {result.stderr[-1000:]}"


def issue_token(client, redirect, account="user"):
    provider = "/apps/oidc"
    verifier = secrets.token_urlsafe(40)
    challenge = urlsafe_b64encode(sha256(verifier.encode()).digest()).decode().rstrip("=")
    state = secrets.token_hex(20)
    params = urlencode({
        "client_id": client, "redirect_uri": redirect, "scope": "openid",
        "response_type": "code", "state": state,
        "code_challenge": challenge, "code_challenge_method": "S256",
    })
    code, _, location = request(provider + "/authorize?" + params, account=account, with_location="full")
    assert code in (302, 303), f"OIDC authorization returned HTTP {code}"
    if urlsplit(location).path.endswith("/consent"):
        query = parse_qs(urlsplit(location).query)
        code, page = request(provider + "/consent?" + urlencode({"t": query["t"][0]}), account=account)
        consent = FormToken()
        consent.feed(page)
        assert code == 200 and consent.page_token, f"OIDC consent returned HTTP {code}"
        code, page = post(provider + "/consent/grant?" + urlencode({"t": query["t"][0]}), {"scopes": "openid"}, consent.page_token, account)
        handoff = FormToken()
        handoff.feed(page)
        location = next((link for link in handoff.links if link.startswith(redirect + "?")), "")
        assert code == 200 and location, f"OIDC consent grant returned HTTP {code}"
    assert location.startswith(redirect + "?"), f"Unexpected OIDC redirect path {urlsplit(location).path}"
    callback = parse_qs(urlsplit(location).query)
    assert callback.get("state") == [state] and callback.get("code"), f"OIDC callback error {callback.get('error', '')}"
    code, body = request(provider + "/token", "--data", urlencode({
        "grant_type": "authorization_code", "code": callback["code"][0], "redirect_uri": redirect,
        "client_id": client, "client_secret": oidc_secret, "code_verifier": verifier,
    }), account="token")
    assert code == 200, f"Token exchange returned HTTP {code}, {json.loads(body).get('error', '')}"
    return json.loads(body)


def configure_sso(new_mailboxes):
    code, page = request(settings_path)
    endpoints = FormToken()
    endpoints.feed(page)
    assert code == 200 and set(endpoints.endpoints) == {"authorize_url", "token_url", "userinfo_url"}
    assert all(url.startswith(origin + "/") for url in endpoints.endpoints.values())
    fixture_request("/fixture/oidc", endpoints.endpoints)
    fields = {"clientId": oidc_client, "redirect": mailcow_redirect}
    if new_mailboxes:
        fields["newMailboxes"] = "on"
    code, body = post(sso_path, fields, token)
    assert code == 200, f"Could not configure SSO, HTTP {code}: {json.loads(body).get('message')}"
    return endpoints.endpoints


if os.environ.get("LAB_UPGRADE_FROM_ARCHIVE"):
    assert oidc_client and os.environ.get("LAB_RELEASE_ARCHIVE"), "An upgrade test requires OIDC and a target package"
    previous_version = occ("config:app:get", "mailcow_integration", "installed_version").strip()
    assert previous_version in ("0.3.0", "0.4.6", "0.5.0")
    engine = "pgsql" if os.environ.get("LAB_POSTGRES_IMAGE") else "sqlite"
    assert occ("config:system:get", "dbtype").strip() == engine
    upgraded_users = {
        "upgrade-active-lab": "fixture-upgrade-active",
        "upgrade-disabled-lab": "fixture-upgrade-disabled",
    }
    upgrade_manifest = []
    for uid, created in upgraded_users.items():
        add_user(uid, user_password)
        owner = secrets.token_hex(32)
        occ("user:setting", uid, "mailcow_provision", "owner", owner)
        upgrade_manifest.append({"uid": uid, "address": uid + "@example.org",
                                 "ownerHash": sha256(owner.encode()).hexdigest(), "created": created})
    occ("user:disable", "upgrade-disabled-lab")
    imported = occ("mailcow:import-legacy", "--apply", stdin=json.dumps(upgrade_manifest)).splitlines()
    assert [json.loads(line)["status"] for line in imported] == ["imported", "imported"]
    old_active, old_disabled = (row["address"] for row in upgrade_manifest)
    old_mailbox = fixture_request("/api/v1/get/mailbox/" + old_active)
    get_report(old_disabled, "Active")
    webmail = "https://mailcow.test:8443/SOGo/"
    assert post(webmail_path, {"url": webmail}, token)[0] == 200
    configure_sso(new_mailboxes=False)
    login("upgrade-active-lab", user_password, account="upgrade")
    issued = issue_token(oidc_client, mailcow_redirect, account="upgrade")
    auth_header = "Authorization: Bearer " + issued["access_token"]
    previous_code, previous_info = request(userinfo_path, "-H", auth_header, account="bearer")
    assert previous_code == 200 and json.loads(previous_info)["email"] == old_active

    app_dir = "/var/www/html/custom_apps/mailcow_integration"
    subprocess.run(["docker", "exec", container, "mv", app_dir, "/tmp/mailcow_integration-before-upgrade"], check=True)
    target_archive = Path(os.environ["LAB_RELEASE_ARCHIVE"])
    with tarfile.open(target_archive) as tar:
        version_file = tar.extractfile("mailcow_integration/appinfo/info.xml")
        assert version_file is not None
        target_version = ET.parse(version_file).findtext("version")
    assert target_version and target_version != previous_version
    with target_archive.open("rb") as archive:
        subprocess.run(["docker", "exec", "-i", container, "tar", "-xzf", "-", "-C", "/var/www/html/custom_apps"], stdin=archive, check=True)
    subprocess.run(["docker", "exec", container, "chown", "-R", "33:33", app_dir], check=True)
    occ("upgrade", "--no-interaction")
    subprocess.run(["docker", "restart", "-t", "10", container], check=True, stdout=subprocess.DEVNULL)
    subprocess.run(["docker", "exec", container, "curl", "-fsS", "--retry", "8", "--retry-connrefused",
                    "--max-time", "3", origin + "/status.php"], check=True, stdout=subprocess.DEVNULL)
    assert occ("config:app:get", "mailcow_integration", "installed_version").strip() == target_version
    assert occ("config:system:get", "dbtype").strip() == engine

    code, page = request(settings_path)
    upgraded_form = FormToken()
    upgraded_form.feed(page)
    assert code == 200 and webmail_link(page) == webmail and upgraded_form.page_token
    token = upgraded_form.page_token
    assert post(check_path, {**valid, "apiKey": ""}, token)[0] == 200
    code, body = post(check_path, {**valid, "apiKey": "", "domain": "absent.example.org"}, token)
    assert code == 400 and "Add the mail domain in mailcow" in json.loads(body)["hint"]
    code, info = request(userinfo_path, "-H", auth_header, account="bearer")
    assert code == 200 and json.loads(info) == json.loads(previous_info)
    get_report(old_active, "Active")
    assert fixture_request("/api/v1/get/mailbox/" + old_active) == old_mailbox
    result = occ("mailcow:import-legacy", "--apply", stdin=json.dumps(upgrade_manifest[1:]))
    assert json.loads(result)["status"] == "already_imported"
    run_retry()
    get_report(old_disabled, "Disabled")
    assert fixture_request("/api/v1/get/mailbox/" + old_disabled)["name"] == "Existing disabled mailbox"
    print(f"PASS upgrade {previous_version} to {target_version} on {engine} preserves API key, SOGo, mailbox bindings and existing OIDC token")
    print("PASS re-import after upgrade disables the existing mailbox of a disabled user")


if oidc_client and not os.environ.get("LAB_UPGRADE_FROM_ARCHIVE"):
    provider = configure_sso(new_mailboxes=True)
    assert post(save_path, {**valid, "apiKey": "", "autoProvision": "on"}, token)[0] == 200
    add_user("pending-sso-lab")
    pending_sso = "pending-sso-lab@example.org"
    get_report(pending_sso, "Missing")
    code, body = post(sso_path, {"clientId": ""}, token)
    assert code == 400 and "let pending changes finish" in json.loads(body)["hint"]
    fixture_request("/fixture/oidc", {**provider, "userinfo_url": origin + "/changed-userinfo"})
    run_retry()
    get_report(pending_sso, "Disabled")
    assert fixture_request("/api/v1/get/mailbox/" + pending_sso)["authsource"] == "mailcow"
    fixture_request("/fixture/oidc", provider)
    run_retry()
    get_report(pending_sso, "Active")
    assert fixture_request("/api/v1/get/mailbox/" + pending_sso)["authsource"] == "generic-oidc"
    configure_sso(new_mailboxes=False)
    assert post(save_path, {**valid, "apiKey": ""}, token)[0] == 200
    print("PASS pending SSO enrollment keeps its provider until retry succeeds")
    print("PASS new SSO mailbox stays disabled until provider settings match")


code, body = post(webmail_path, {"url": "javascript:alert(1)"}, token)
assert code == 400 and "https://mail.example.org/SOGo/" in json.loads(body)["hint"]
url = "https://mailcow.test:8443/SOGo/"
code, body = post(webmail_path, {"url": url}, token)
assert code == 200 and json.loads(body)["url"] == url
code, page = request(settings_path)
assert code == 200 and 'id="mailcow-webmail-form"' in page and webmail_link(page) == url
for section in ("start", "api", "oidc", "rules", "report"):
    assert f'id="mailcow-guide-{section}"' in page
assert "https://mailcow.test:8443/admin" in page and "alex@example.org" in page
assert api_key not in page and (not oidc_secret or oidc_secret not in page)
print("PASS admin setup guides use the saved server and domain without credentials")
code, page = request("/settings/user", account="user")
assert code == 200 and webmail_link(page) == url
code, body = post(webmail_path, {"url": ""}, token)
assert code == 200 and json.loads(body)["url"] == ""
code, page = request(settings_path)
assert code == 200 and webmail_link(page) is None
print("PASS SOGo settings, navigation link and validation")

add_user("no-enrollment")
for uid in ("legacy-disabled-lab", "legacy-existing-disabled-lab"):
    add_user(uid)
    occ("user:disable", uid)
unmanaged = sha256(b"no-enrollment@example.org").hexdigest()
code, body = post(report_path + unmanaged, {}, token)
assert code == 404 and "Reload this page" in json.loads(body)["hint"], "Enrollment must default to off"
code, _ = post(save_path, {**valid, "apiKey": "", "autoProvision": "on"}, token)
assert code == 200, "Could not enable provisioning"
add_user("mailbox-lab")
mailbox = "mailbox-lab@example.org"
get_report(mailbox, "Active", hint="")
code, page = request(settings_path)
assert code == 200 and 'id="mailcow-report-check"' in page and mailbox in page
code, page = request(settings_path + "?mailcowPage=1")
assert code == 200 and "Previous page" in page
print("PASS immediate mailbox creation with the configured quota and report button")

mib = 1048576
item = sha256(mailbox.encode()).hexdigest()
quota_path = report_path + item + "/quota"
summary_path = report_path.removesuffix("report/") + "summary"
ids_path = report_path.removesuffix("report/") + "check-ids"
code, raw = post(report_path + item, {}, token)
metrics = json.loads(raw)
assert metrics["limit"] == 5120 * mib and metrics["used"] == 1024 * mib and metrics["editable"]
assert item in json.loads(post(ids_path, {}, token)[1])["ids"]
assert item not in json.loads(post(ids_path, {"after": item}, token)[1])["ids"]
assert post(ids_path, {"after": "invalid"}, token)[0] == 400
assert json.loads(post(summary_path, {}, token)[1])["measured"] >= 1
for value in (0, 1048577, "2048", True, 1.5):
    assert post(quota_path, {"quota": value, "expectedBytes": 5120 * mib}, token)[0] == 400
for value in (500, 9876, 10241):
    assert post(quota_path, {"quota": value, "expectedBytes": 5120 * mib}, token)[0] == 409
assert post(quota_path, {"quota": 1200, "expectedBytes": 1024 * mib}, token)[0] == 409
fixture_request("/fixture/outage", {})
get_report(mailbox, "Mailcow could not be checked")
code, page = request(settings_path + "?mailcowSearch=mailbox-lab&mailcowFilter=attention")
assert code == 200 and mailbox in page and "Mailcow could not be checked" in page
assert post(quota_path, {"quota": 1200, "expectedBytes": 5120 * mib}, token)[0] == 409
get_report(mailbox, "Active")
assert post(quota_path, {"quota": 1200, "expectedBytes": 5120 * mib})[0] in (403, 412)
before = fixture_request("/api/v1/get/mailbox/" + mailbox)
code, raw = post(quota_path, {"quota": 1200, "expectedBytes": 5120 * mib}, token)
assert code == 200 and json.loads(raw)["limit"] == 1200 * mib, (code, raw[:200])
assert fixture_request("/api/v1/get/mailbox/" + mailbox) == {**before, "quota": str(1200 * mib)}
assert post(quota_path, {"quota": 2100, "expectedBytes": 5120 * mib}, token)[0] == 409
assert json.loads(post(summary_path, {}, token)[1])["full"] >= 1
code, page = request(settings_path + "?mailcowSearch=MAILBOX-LAB&mailcowFilter=full")
assert code == 200 and mailbox in page and "Matches: 1" in page
code, page = request(settings_path + "?mailcowSearch=mailbox-lab&mailcowFilter=disabled")
assert code == 200 and mailbox not in page and "Matches: 0" in page
assert json.loads(post(report_path + item + "/history", {}, token)[1])["entries"][0]["source"] == "Quota change"
print("PASS storage, filters, quota bounds, stale edits, read-back verification and history")

occ("user:disable", "mailbox-lab")
get_report(mailbox, "Disabled", hint="")
assert post(quota_path, {"quota": 2000, "expectedBytes": 1200 * mib}, token)[0] == 409
occ("user:enable", "mailbox-lab")
get_report(mailbox, "Active")
print("PASS immediate disable and re-enable on account events")

occ("user:disable", "mailbox-lab")
fixture_request("/fixture/remove", {"address": mailbox})
get_report(mailbox, "Missing", hint="")
occ("user:enable", "mailbox-lab")
get_report(mailbox, "Active")
assert int(fixture_request("/api/v1/get/mailbox/" + mailbox)["quota"]) == 1200 * mib
print("PASS mailbox recreation on re-enable when missing")

add_user("reserved")
get_report("reserved@example.org", "Mailbox belongs to another account or is unlinked", hint="Verify who owns this address")
code, page = request(settings_path)
assert code == 200 and '<span class="mailcow-hint" data-hint>Verify who owns this address' in page
print("PASS mailbox conflict diagnostics in the saved report and on refresh")
occ("user:disable", "reserved")
get_report("reserved@example.org", "Mailbox belongs to another account or is unlinked")
assert fixture_request("/api/v1/get/mailbox/reserved@example.org")["active_int"] == 1
occ("user:delete", "mailbox-lab")
get_report(mailbox, "Disabled")
add_user("mailbox-lab")
get_report(mailbox, "Disabled")
print("PASS unlinked mailbox and reused login cannot take over an address")

add_user("retry-lab")
get_report("retry-lab@example.org", "Missing", hint="API write access")
for localpart in ("retry-lookup-lab", "retry-response-lab", "disabled-before-retry-lab"):
    add_user(localpart)
    get_report(localpart + "@example.org", "Pending")
    assert fixture_request("/api/v1/get/mailbox/" + localpart + "@example.org")["active_int"] == 0
occ("user:disable", "disabled-before-retry-lab")
get_report("disabled-before-retry-lab@example.org", "Disabled")
add_user("retry-replaced-lab")


run_retry()
get_report("retry-lab@example.org", "Active")
get_report("retry-lookup-lab@example.org", "Active")
get_report("retry-response-lab@example.org", "Active")
get_report("disabled-before-retry-lab@example.org", "Disabled")
for localpart in ("retry-lookup-lab", "retry-response-lab", "disabled-before-retry-lab"):
    box = fixture_request("/api/v1/get/mailbox/" + localpart + "@example.org")
    assert box["name"] == localpart and box["tags"] == ["default"]
get_report("retry-replaced-lab@example.org", "Mailbox belongs to another account or is unlinked")
occ("user:disable", "retry-replaced-lab")
replacement = fixture_request("/api/v1/get/mailbox/retry-replaced-lab@example.org")
assert replacement["name"] == "Manually created" and replacement["active_int"] == 1
print("PASS durable background retry after a transient API failure")
print("PASS delivery uncertainty recovers the same mailbox and preserves its display name and tags")

add_user("write-denied-lab")
get_report("write-denied-lab@example.org", "Missing", hint="Mailcow refused a change")
write_path = report_path + sha256(b"write-denied-lab@example.org").hexdigest()
code, body = post(write_path + "/history", {}, token)
entries = json.loads(body)["entries"]
assert code == 200 and entries[0]["nextAt"] > entries[0]["attemptedAt"] and entries[0]["reason"]
code, body = post(write_path + "/retry", {}, token)
assert code == 200 and json.loads(body)["status"] == "Active"
get_report("write-denied-lab@example.org", "Active", hint="")
code, body = post(write_path + "/history", {}, token)
assert code == 200 and json.loads(body)["entries"][0]["source"] == "Manual retry"
assert post(write_path + "/retry", {}, token)[0] == 409
print("PASS operation history records the rejected write and the manual retry")

for path, payload in ((summary_path, {}), (ids_path, {}), (quota_path, {"quota": 3000, "expectedBytes": 1200 * mib}), (webmail_path, {"url": url}), (report_path + sha256(mailbox.encode()).hexdigest(), {})):
    code, _ = post(path, payload, parser.page_token or parser.form_token, account="user")
    assert code == 403
print("PASS non-admin cannot change the SOGo link or check the report")

for path in (enrollment_path + "/preview", enrollment_path, enrollment_path + "/rules", clients_path,
             write_path + "/retry", write_path + "/history"):
    code, _ = post(path, {}, parser.page_token or parser.form_token, account="user")
    assert code == 403, (path, code)
print("PASS non-admin cannot access the new administration operations")

add_user("missed-delete")
get_report("missed-delete@example.org", "Active")
for uid in ("missed-disable", "manual-disable"):
    add_user(uid)
    get_report(uid + "@example.org", "Missing")
occ("app:disable", "mailcow_integration")
occ("user:delete", "missed-delete")
for uid in ("missed-disable", "manual-disable"):
    occ("user:disable", uid)
occ("app:enable", "mailcow_integration")
manual_path = report_path + sha256(b"manual-disable@example.org").hexdigest()
assert post(manual_path + "/retry", {}, token)[0] == 200
run_retry()
for uid in ("missed-disable", "manual-disable"):
    assert fixture_request("/api/v1/get/mailbox/" + uid + "@example.org") == []
    route = report_path + sha256((uid + "@example.org").encode()).hexdigest()
    assert json.loads(post(route + "/history", {}, token)[1])["entries"][0]["desired"] == "Disabled"
    occ("user:enable", uid)
    get_report(uid + "@example.org", "Active")
print("PASS manual and scheduled retries respect a missed disable, then allow an explicit re-enable")
add_user("missed-delete")
get_report("missed-delete@example.org", "Disabled")
print("PASS a recreated local account cannot inherit an old mailbox after a missed delete event")

legacy_owner = secrets.token_hex(32)
occ("user:setting", "mailcow-lab-user", "mailcow_provision", "owner", legacy_owner)
candidates = json.loads(occ("mailcow:legacy-candidates"))
assert [item for item in candidates if item["uid"] == "mailcow-lab-user"] == [
    {"uid": "mailcow-lab-user", "address": "mailcow-lab-user@example.org", "owner": legacy_owner}
]
manifest = [{
    "uid": "mailcow-lab-user", "address": "mailcow-lab-user@example.org",
    "ownerHash": sha256(legacy_owner.encode()).hexdigest(), "created": "fixture-legacy",
}]
dry_run = occ("mailcow:import-legacy", stdin=json.dumps(manifest))
assert json.loads(dry_run)["status"] == "ready"
legacy_id = sha256(b"mailcow-lab-user@example.org").hexdigest()
code, _ = post(report_path + legacy_id, {}, token)
assert code == 404, "Preview unexpectedly imported the mailbox"
bad = occ_result("mailcow:import-legacy", "--apply", stdin=json.dumps([{**manifest[0], "created": "replaced"}]))
assert bad.returncode != 0 and json.loads(bad.stdout)["status"] == "mailbox_changed"
assert json.loads(occ("mailcow:import-legacy", "--apply", stdin=json.dumps(manifest)))["status"] == "imported"
assert json.loads(occ("mailcow:import-legacy", "--apply", stdin=json.dumps(manifest)))["status"] == "already_imported"
get_report("mailcow-lab-user@example.org", "Active")
assert fixture_request("/api/v1/get/mailbox/mailcow-lab-user@example.org")["authsource"] == "generic-oidc"
print("PASS legacy import preview, stale mailbox rejection, apply and idempotence")

disabled_proof = []
for uid, created in (("legacy-disabled-lab", "fixture-legacy-disabled"),
                     ("legacy-existing-disabled-lab", "fixture-legacy-existing-disabled")):
    owner = secrets.token_hex(32)
    occ("user:setting", uid, "mailcow_provision", "owner", owner)
    disabled_proof.append({"uid": uid, "address": uid + "@example.org",
                           "ownerHash": sha256(owner.encode()).hexdigest(), "created": created})
assert all(json.loads(line)["status"] == "imported" for line in
           occ("mailcow:import-legacy", "--apply", stdin=json.dumps(disabled_proof)).splitlines())
assert all(fixture_request("/api/v1/get/mailbox/" + proof["address"])["active_int"] == 1 for proof in disabled_proof)

# Represent a disabled binding imported by 0.3.0, which did not queue a mismatch.
legacy_state = r'''
    require "lib/base.php";
    \OCP\Server::get(\OCP\IDBConnection::class)->executeStatement(
        "UPDATE *PREFIX*mailcow_accounts SET due = 0, status = ? WHERE address = ?", ["active", $argv[1]]);
'''
subprocess.run(
    ["docker", "exec", "-u", "www-data", "-w", "/var/www/html", container, "php", "-r", legacy_state, disabled_proof[1]["address"]],
    capture_output=True, text=True, check=True,
)
assert json.loads(occ("mailcow:import-legacy", "--apply", stdin=json.dumps(disabled_proof[1:])))["status"] == "already_imported"
run_retry()
for proof in disabled_proof:
    get_report(proof["address"], "Disabled")
print("PASS disabled legacy mailboxes are queued on import and re-import")

occ("user:enable", "legacy-existing-disabled-lab")
occ("app:disable", "mailcow_integration")
occ("user:disable", "legacy-existing-disabled-lab")
occ("app:enable", "mailcow_integration")
get_report(disabled_proof[1]["address"], "Active")
assert json.loads(occ("mailcow:import-legacy", "--apply", stdin=json.dumps(disabled_proof[1:])))["status"] == "already_imported"
run_retry()
get_report(disabled_proof[1]["address"], "Disabled")
print("PASS verified re-import corrects a stale active binding after a missed disable")

code, body = request(userinfo_path, account="bearer")
assert code == 401 and json.loads(body)["error"] == "invalid_token"


if oidc_client:
    configure_sso(new_mailboxes=True)
    redirect = mailcow_redirect
    code, body = post(sso_path, {"clientId": oidc_client, "redirect": "https://other.test/"}, token)
    assert code == 400 and "trailing slash" in json.loads(body)["hint"]
    code, _ = post(sso_path, {"clientId": secrets.token_hex(20), "redirect": redirect}, token)
    assert code == 400
    add_user("new-sso-lab")
    get_report("new-sso-lab@example.org", "Active")
    assert fixture_request("/api/v1/get/mailbox/new-sso-lab@example.org")["authsource"] == "generic-oidc"
    print("PASS configured Generic-OIDC and automatic SSO for new mailboxes")

    switch_path = report_path + sha256(b"new-sso-lab@example.org").hexdigest() + "/sso"
    code, _ = post(switch_path, {"enable": False}, token)
    assert code == 200 and fixture_request("/api/v1/get/mailbox/new-sso-lab@example.org")["authsource"] == "mailcow"
    code, _ = post(switch_path, {"enable": True}, token)
    assert code == 200 and fixture_request("/api/v1/get/mailbox/new-sso-lab@example.org")["authsource"] == "generic-oidc"
    print("PASS reversible authentication source for an existing linked mailbox")

    fixture_request("/api/v1/edit/mailbox", {"items": ["new-sso-lab@example.org"], "attr": {"authsource": "mailcow"}})
    base_path = switch_path.removesuffix("/sso")
    code, body = post(base_path, {}, token)
    drift = json.loads(body)
    assert code == 200 and drift["canRetry"] and "SSO" in drift["status"] and "Generic-OIDC" in drift["hint"]
    assert fixture_request("/api/v1/get/mailbox/new-sso-lab@example.org")["authsource"] == "mailcow"
    assert post(base_path + "/retry", {}, token)[0] == 200
    assert fixture_request("/api/v1/get/mailbox/new-sso-lab@example.org")["authsource"] == "generic-oidc"
    assert not json.loads(post(base_path, {}, token)[1])["canRetry"]
    print("PASS report detects SSO drift without writing and a manual retry restores Generic-OIDC")

    tokens = issue_token(oidc_client, redirect)
    bearer = "Authorization: Bearer " + tokens["access_token"]
    code, _ = request("/apps/oidc/userinfo", "-H", bearer, account="bearer")
    assert code == 200, f"OIDC provider UserInfo returned HTTP {code}"
    code, body = request(userinfo_path, "-H", bearer, account="bearer")
    claims = json.loads(body)
    assert code == 200 and claims["email"] == "mailcow-lab-user@example.org" and claims["sub"] == "mailcow-lab-user", f"Mailcow UserInfo returned HTTP {code}"
    wrong = issue_token("other" + oidc_client, "https://other.test/")
    for rejected in (tokens["id_token"], wrong["access_token"], "invalid"):
        code, _ = request(userinfo_path, "-H", "Authorization: Bearer " + rejected, account="bearer")
        assert code == 401
    occ("user:disable", "mailcow-lab-user")
    code, _ = request(userinfo_path, "-H", bearer, account="bearer")
    assert code == 401
    get_report("mailcow-lab-user@example.org", "Disabled")
    print("PASS real authorization-code flow and UserInfo with client, token and disabled-account checks")


code, body = post(check_path, valid, token)
report = json.loads(body)["diagnostics"]
assert code == 200 and report["result"] == "passed" and any(step["state"] == "private" for step in report["steps"])
code, body = post(check_path, {**valid, "apiKey": "invalid-key-for-the-fixture"}, token)
report = json.loads(body)["diagnostics"]
assert code == 400 and next(step for step in report["steps"] if step["step"] == "api")["state"] == "failed"
assert "domain" in {step["step"] for step in report["steps"] if step["state"] == "skipped"}
assert not any(item in json.dumps(report) for item in (api_key, fixture_ip, "example.org", "mailcow.test", "invalid-key-for-the-fixture"))
print("PASS diagnostics show ordered results and contain no connection secrets or addresses")

rules_path = enrollment_path + "/rules"
occ("group:add", "mailcow-team")
occ("group:add", "mailcow-priority")
rules = [
    {"group": "mailcow-priority", "domain": "team.example.org", "quota": 2048},
    {"group": "mailcow-team", "domain": "example.org", "quota": 5120},
]
code, _ = post(rules_path, {"rules": [{**rules[0], "domain": "inactive.example.org"}], "restricted": True}, token)
assert code == 400
assert post(rules_path, {"rules": rules, "restricted": True}, token)[0] == 200
code, _ = post(save_path, {**valid, "apiKey": "", "autoProvision": "on"}, token)
assert code == 200, "Could not enable automatic enrollment for group tests"
add_user("policy-no-match-lab")
code, body = post(enrollment_path + "/preview", {"search": "policy-no-match-lab", "page": 0}, token)
assert code == 200 and not json.loads(body)["rows"][0]["ready"]
assert fixture_request("/api/v1/get/mailbox/policy-no-match-lab@example.org") == []
occ("group:adduser", "mailcow-priority", "policy-no-match-lab")
get_report("policy-no-match-lab@team.example.org", "Active")
policy_password = "Test!Pass9-" + secrets.token_hex(18)
occ("user:add", "--password-from-env", "--group", "mailcow-team", "--group", "mailcow-priority",
    "policy-group-lab", password=policy_password + "\n")
group_box = fixture_request("/api/v1/get/mailbox/policy-group-lab@team.example.org")
assert int(group_box["quota"]) == 2048 * 1048576 and group_box["active_int"] == 1
assert fixture_request("/api/v1/get/mailbox/policy-group-lab@example.org") == []
occ("group:removeuser", "mailcow-priority", "policy-group-lab")
occ("user:disable", "policy-group-lab")
get_report("policy-group-lab@team.example.org", "Disabled")
occ("user:enable", "policy-group-lab")
get_report("policy-group-lab@team.example.org", "Active")
login("policy-group-lab", policy_password, account="policy")
if oidc_client:
    issued = issue_token(oidc_client, mailcow_redirect, account="policy")
    code, body = request(userinfo_path, "-H", "Authorization: Bearer " + issued["access_token"], account="bearer")
    assert code == 200 and json.loads(body)["email"] == "policy-group-lab@team.example.org"
print("PASS group enrollment applies the first domain and quota rule and preserves binding and SSO after group changes")

code, _ = post(save_path, {**valid, "apiKey": ""}, token)
assert code == 200
wizard_password = "Test!Pass9-" + secrets.token_hex(18)
add_user("wizard-lab", wizard_password)
occ("group:adduser", "mailcow-team", "wizard-lab")
code, body = post(enrollment_path + "/preview", {"search": "wizard-lab", "page": 0}, token)
row, = json.loads(body)["rows"]
assert code == 200 and row["ready"] and row["quota"] == 5120
assert fixture_request("/api/v1/get/mailbox/wizard-lab@example.org") == []
selection = {key: row[key] for key in ("uid", "address", "quota")}
assert post(enrollment_path, {**selection, "quota": 1}, token)[0] == 409
assert post(enrollment_path, selection, token)[0] == 200
assert post(enrollment_path, selection, token)[0] == 409
get_report(row["address"], "Active")
occ("user:enable", "reserved")
code, body = post(enrollment_path + "/preview", {"search": "reserved", "page": 0}, token)
assert code == 200 and "Address in use" in json.loads(body)["rows"][0]["label"]
print("PASS wizard previews availability, rejects stale selection and duplicate enrollment, and creates a selected mailbox")

assert post(clients_path, {"host": "https://mail.example.org", "smtp": "587"}, token)[0] == 400
assert post(clients_path, {"host": "mail.example.org", "smtp": "587"}, token)[0] == 200
login("wizard-lab", wizard_password, account="wizard")
code, page = request("/settings/user/mailcow-client", account="wizard")
assert code == 200 and all(value in page for value in ("wizard-lab@example.org", "mail.example.org", "993", "587", "STARTTLS"))
assert 'id="mailcow-guide-password"' in page and "App Passwords" in page
details = page.split('<dl class="mailcow-endpoints">', 1)[1].split('</dl>', 1)[0]
assert details.count("<div>") == details.count("<dt>") == details.count("<dd>") == 3
assert "<span>· 993 · SSL/TLS</span>" in details and "<span>· 587 · STARTTLS</span>" in details
assert api_key not in page
print("PASS a user sees their own client settings and no API credential")

personal = "/apps/mailcow_integration/personal/"
wizard_form = FormToken()
wizard_form.feed(page)
wt = wizard_form.page_token or wizard_form.form_token
assert wt and 'id="mailcow-dashboard"' in page and 'data-kind="passwords"' not in page


def overview():
    status, content = post(personal + "overview", {}, wt, account="wizard")
    assert status == 200 and api_key not in content and "fixture-hash" not in content
    return json.loads(content)


def manage(kind, action, value, **extra):
    return post(personal + "manage", dict(kind=kind, action=action, value=value, **extra), wt, account="wizard")


initial = overview()
assert initial["used"] == 1073741824 and initial["limit"] == 5368709120
assert "aliases" not in initial and "passwords" not in initial
assert manage("passwords", "create", "Gmail")[0] == 403
assert manage("aliases", "create", "shop")[0] == 403
assert post(personal + "manage", {}, account="wizard")[0] in (403, 412)
preferences = {"host": "mail.example.org", "smtp": "587", "aliases": "on", "passwords": "on"}
assert post(clients_path, preferences, wt, account="wizard")[0] == 403
assert post(clients_path, preferences, token)[0] == 200
code, page = request("/settings/user/mailcow-client", account="wizard")
assert code == 200 and 'data-kind="passwords"' in page and 'data-kind="aliases"' in page
assert overview()["passwords"] == overview()["aliases"] == []
assert manage("passwords", "create", "<script>")[0] == 409
for invalid in ("admin@example.org", "alias,other", "x/y", "a--b", "a" * 29, "x\nb"):
    assert manage("aliases", "create", invalid)[0] == 409
assert manage("passwords", "revoke", "7")[0] == 403
assert manage("aliases", "revoke", "8")[0] == 403
assert manage("passwords", "create", ["bad"])[0] == 409
code, response = manage("passwords", "create", "Gmail", username="reserved@example.org")
assert code == 200, f"app password creation failed ({code})"
secret = json.loads(response)["secret"]
assert len(secret) >= 32 and api_key not in response
assert manage("passwords", "create", "gmail")[0] == 409
code, response = manage("aliases", "create", "shop-1", goto="other@example.org")
assert code == 200
alias = json.loads(response)["alias"]
snapshot = overview()
assert alias == snapshot["prefix"] + "shop-1@example.org"
assert secret not in json.dumps(snapshot)
device, = snapshot["passwords"]
extra, = snapshot["aliases"]
assert device["name"] == "Gmail" and extra["name"] == alias and extra["active"]
assert set(device) == {"name", "ref", "active"}
assert manage("aliases", "revoke", device["ref"])[0] == 403
assert manage("passwords", "revoke", extra["ref"])[0] == 403
assert manage("aliases", "create", "shop-1")[0] == 409
forged = {"kind": "passwords", "action": "revoke", "value": device["ref"], "username": "wizard-lab@example.org"}
assert post(personal + "manage", forged, token)[0] in (403, 409)
assert overview()["passwords"] == [device]
fixture_request("/fixture/outage", {"wizard": True})
assert manage("passwords", "revoke", device["ref"])[0] == 409
assert overview()["passwords"] == [device]
assert manage("passwords", "revoke", device["ref"])[0] == 200
assert manage("passwords", "revoke", device["ref"])[0] == 403
assert manage("aliases", "revoke", extra["ref"])[0] == 200
assert overview()["passwords"] == overview()["aliases"] == []
print("PASS opt-in, mailbox isolation, one-time credential display, aliases, CSRF and verified revocation")


occ("app:enable", "notifications")
alert_path = report_path + sha256(b"wizard-lab@example.org").hexdigest()
fixture_request("/fixture/deny-disable", {"address": "wizard-lab@example.org", "deny": True})
fixture_request("/fixture/domain-unavailable", {"unavailable": True})
occ("user:disable", "wizard-lab")
maintenance = r'''
    require "lib/base.php";
    \OCP\Server::get(\OCP\App\IAppManager::class)->loadApps();
    $job = \OCA\MailcowIntegration\BackgroundJob\MaintainMailboxes::class;
    $jobList = \OCP\Server::get(\OCP\BackgroundJob\IJobList::class);
    if (!$jobList->has($job, null)) {
        exit(11);
    }
    if ($argv[1] === "age") {
        \OCP\Server::get(\OCP\IDBConnection::class)->executeStatement(
            "UPDATE *PREFIX*mailcow_accounts SET failure_since = 1 WHERE address = ? AND failure_since > 0", ["wizard-lab@example.org"]);
        \OCP\Server::get(\OCP\IAppConfig::class)->setValueInt("mailcow_integration", "connection_failure_since", 1);
    }
    foreach ($jobList->getJobsIterator($job, 1, 0) as $instance) {
        $instance->setLastRun(0);
        $instance->start($jobList);
    }
'''


def maintain(mode):
    subprocess.run(["docker", "exec", "-u", "www-data", "-w", "/var/www/html", container,
                    "php", "-r", maintenance, mode], capture_output=True, text=True, check=True)


def alerts(account):
    code, body = request("/ocs/v2.php/apps/notifications/api/v2/notifications?format=json", "-H",
                         "OCS-APIRequest: true", account=account)
    if code == 204:
        return []
    assert code == 200, (account, code)
    return [notice for notice in json.loads(body)["ocs"]["data"] if notice["app"] == "mailcow_integration"]


maintain("initial")
assert alerts("admin") == []
maintain("age")
maintain("again")
admin_alerts = alerts("admin")
assert len(admin_alerts) == 2 and alerts("policy") == [], [notice["subject"] for notice in admin_alerts]
fixture_request("/fixture/domain-unavailable", {"unavailable": False})
fixture_request("/fixture/deny-disable", {"address": "wizard-lab@example.org", "deny": False})
assert post(alert_path + "/retry", {}, token)[0] == 200
get_report("wizard-lab@example.org", "Disabled")
maintain("recover")
assert alerts("admin") == []
print("PASS sustained domain and disable failures alert administrators once and clear on recovery")
