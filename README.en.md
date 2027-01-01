# Mailcow Integration

Manage mailcow mailboxes in **Nextcloud → Administration → Mailboxes**. The app ID is `mailcow_integration`. [Русская инструкция](README.md) · [Data handling](PRIVACY.md)

## Setup

1. Install and enable Mailcow Integration on Nextcloud 35. For a manual installation, extract the app archive in the Nextcloud custom apps directory and run `occ app:enable mailcow_integration`.
2. In **Administration → Mailboxes**, enter the HTTPS address of your mailcow web interface, the mailbox domain and an API key. The server hostname and mailbox domain can differ. The app verifies the certificate against the server hostname even when you pin a private address.
3. Allow the Nextcloud server's outgoing address in the mailcow API settings. A read-only key can check the connection. Creating mailboxes and changing access require a write-enabled key. Click **Check connection**, then **Save**.
4. Enable automatic management if you want to create mailboxes for local Nextcloud accounts as they are created or enabled. Test it with a new account whose address is available.

The app maps the lowercase account ID to the configured mailbox domain. The default quota for a new mailbox is 5 GiB. The first matching group rule can override the domain and quota for new bindings. Set the domain capacity and allowed quota in mailcow before enabling management. The app uses a temporary name during creation so it can confirm the mailbox if the API reply is lost. After confirmation it sets the ordinary display name. Disabling or deleting a linked account disables access to the mailbox and preserves its messages. Where mailcow is temporarily unavailable, Nextcloud background jobs retry the operation. Already linked mailboxes remain managed when enrollment of new accounts is paused.

## Mailbox status and quotas

Search by user ID or address and filter the results. Pages contain up to 25 bindings. Totals always cover all bindings. The 80% filter excludes unlimited mailboxes and distinguishes unknown usage from zero.

**Review all mailboxes** compares every binding with Nextcloud and mailcow across all pages, regardless of filters. It does not change access or messages. Keep the tab open or click **Stop review**. If the API is temporarily unavailable, the report flags the issue and retains the last confirmed figures and timestamp. Reapply the filter to update the results.

After checking an active mailbox, choose **Change quota**, enter the limit in MiB (5120 for 5 GiB) and click **Apply quota**. The app verifies the current limit and usage before writing, rejects limits below current usage and reads the result back. The confirmed value is saved for mailbox restoration. Group rules remain unchanged.

In **Mailbox status**, click **Check now** to refresh the state of the current page. Existing mailboxes with unverified ownership are reported as conflicts. The legacy import accepts only mailboxes verified by the previous integration.

**Operation log** shows up to ten recent operations per mailbox, including the origin, desired state, outcome and the next retry. Operations are retained for 30 days. **Retry operation** runs the usual ownership checks and uses the existing retry queue. Nextcloud notifies administrators about a connection or mailbox disable failure that persists for at least 15 minutes.

Use **Mailboxes for existing users** to preview addresses and select enabled local users with available addresses. Enrollment rechecks availability, policy and quota. For an address already in use, verify ownership before using the legacy import.

**Enrollment rules** select a domain and quota for new enrollments using the first matching Nextcloud group. You can restrict enrollment to users with a matching rule. Otherwise, unmatched users use the default mail domain and 5 GiB quota. Group changes leave existing bindings and quotas in place.

## Personal mailbox

Under **Personal settings → Mail client settings**, users can refresh the current storage usage, limit and sign-in method. In **Administration → Mailboxes → Mail client settings**, administrators can independently enable app passwords and receiving aliases. Both permissions default to off. These controls use the integration API key on behalf of all verified active local mailbox owners. Only enable them where your policy permits this. Disabling the controls leaves existing passwords and aliases intact.

- Enter a device name and create an IMAP and SMTP password. Copy it within 60 seconds. If lost, revoke it and create another. Reauthentication may be required. The clipboard is not cleared automatically.
- Enter a suffix such as **shop-1** and check the preview. The app supplies a binding-specific prefix and the mailbox domain. Incoming mail goes only to your mailbox.
- Each binding supports up to 10 passwords and 10 aliases created here. Manage unrelated records in mailcow. If an operation is not confirmed, refresh and check the list before retrying. Check API permissions and compatibility for app-passwd and alias. The domain alias response must fit within 128 KiB.

## Webmail and clients

Enter your SOGo HTTPS URL to add a webmail shortcut to the Nextcloud app menu. To offer Nextcloud sign-in, install OIDC Identity Provider 2.6.5 and create a dedicated confidential client with a single exact HTTPS callback for mailcow. Copy the three URLs displayed under **Sign in with Nextcloud** into mailcow Generic-OIDC. Use the `openid` scope, enable TLS verification and disable automatic mailbox creation at first sign-in. Verify and save the client details in the Mailboxes settings before switching existing mailboxes. Nextcloud enforces the authentication methods configured there, including its second factor.

Gmail, Nextcloud Mail and other IMAP or SMTP clients use a separate mailcow app password. Add the account to Nextcloud Mail manually with that password. Check incoming and outgoing authentication before switching an existing mailbox to SSO.

Users with an active managed mailbox can find their address, server, IMAP and SMTP ports, and app password instructions under **Personal settings → Mail client settings**. The administrator can specify a client-facing hostname and SMTP port in **Administration → Mailboxes**.

A new SSO mailbox stays disabled until mailcow confirms its authentication setup. Nextcloud retries after a temporary failure. Queued SSO mailboxes count when checking whether the SSO connection can be removed.

## Troubleshooting

In **Administration → Mailboxes**, follow the hint shown next to the error. After correcting the settings, use **Check connection** or **Check now** in the report. **Check now** reads mailbox state for the current page. [Nextcloud Cron](https://docs.nextcloud.com/server/stable/admin_manual/configuration_server/background_jobs_configuration.html) processes queued changes.

The connection diagnostics show the result of each step. The downloadable JSON contains the check time and result codes. It excludes server addresses, credentials and API replies.

| Error | What to check |
| --- | --- |
| Certificate or connection failure | Check DNS and HTTPS connectivity from the Nextcloud server. Use the certificate hostname and serve the full certificate chain. |
| API or mailbox update rejected | Check the API key and allowed source IP. For changes, verify write access and check the domain's mailbox and quota limits. |
| Mail domain missing or disabled | Add or enable the domain in mailcow. In Nextcloud, enter the part of the mailbox address after @. |
| Mailbox ownership conflict | Verify the mailbox owner in mailcow. Follow the [legacy import guide](README.md#перенос-со-старого-моста) for a mailbox managed by the previous integration. |
| SSO settings rejected | Compare the three OIDC endpoints, dedicated client credentials and exact HTTPS redirect URL, including its trailing slash if present. |

## Compatibility and support

The declared compatibility range is Nextcloud 35. The integration suite was exercised on Nextcloud 35.0.3.2 with PHP 8.5.13. The full OIDC suite uses Identity Provider 2.6.5 and a test mailcow API. Older Nextcloud versions and other versions of the OIDC provider are outside the tested range.

Report bugs in this repository. Include the Nextcloud and mailcow versions and the result shown in Mailboxes. Redact API keys, OIDC secrets, passwords and real mailbox addresses from diagnostic excerpts.

## Development

For the report tests, use PHP with mbstring and Node.js with Playwright and Chromium. Set `PHP_BINARY` and `CHROMIUM_PATH` when needed.

```bash
php tests/report.php
node tests/report-ui.cjs
node tests/personal-ui.cjs
php tests/personal.php
node tests/enrollment-ui.cjs
node tests/layout.cjs
```

Run the integration suite in an isolated Docker network with an installed Nextcloud 35 Apache image.

```bash
bash tests/isolated.sh nextcloud:35-apache
```

Set `LAB_OIDC_APP_DIR` to an extracted copy of OIDC Identity Provider 2.6.5 to exercise SSO. Set `LAB_RELEASE_ARCHIVE` to test an application archive on a clean installation.

Set `LAB_POSTGRES_IMAGE` to an installed PostgreSQL image to run the suite against that database. Set `LAB_UPGRADE_FROM_ARCHIVE` to a 0.3.0, 0.4.6 or 0.5.0 package alongside the newer `LAB_RELEASE_ARCHIVE` and the OIDC provider directory to test an upgrade with existing mailboxes and login state.

Licensed under AGPL-3.0-or-later. See [COPYING](mailcow_integration/COPYING).
