=== Bigfoot Content Health ===
Contributors: ibigfoot
Tags: content audit, content health, editorial workflow, content governance
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.7.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Editorial content reviews, under your control. Understand content debt and review findings without a synthetic SEO score.

== Description ==

**Editorial content reviews, under your control.**

Bigfoot Content Health helps you review published WordPress pages and posts, identify potential issues and keep editorial decisions in your hands. It makes content debt easier to see without treating every old page as a problem.

**Detect → Assess → Review → Resolve → Recheck**

See individual findings in context, decide which ones need attention and keep track of editorial reviews. There is **no** artificial Content Health or SEO score. Age alone is not a defect: the risk depends on what a page or post says and why readers rely on it.

= What's included in 0.7.0? =

* **See all published content:** use Overview, Findings and All Content to browse published WordPress pages and posts, including those without findings.
* **Keep editorial context:** distinguish between Current and Historical content. Historical posts are not automatically treated as outdated Current pages.
* **Record reviews separately:** distinguish Published, Modified and Reviewed dates. Marking content as Reviewed does not change its publication or modification timestamp.
* **Inspect findings:** review editorial freshness for Current content, broken or unavailable HTTP/HTTPS links, HTTP/HTTPS redirects (including links to PDFs), and missing or empty image alt text.
* **Decide what needs action:** keep findings Open, intentionally mark them Accepted outside the active workload, or see them become Resolved after a later complete recheck.
* **Run scans when you choose:** use small, resumable scan steps with progress, continue and cancel controls. Starting or controlling a scan requires the WordPress `manage_options` capability; no background scans are scheduled.
* **Language support:** English original strings; German WordPress admin translations when the corresponding WordPress language pack is installed.

The plugin does not edit content for you, schedule checks, maintain a multi-entry Review History/audit trail or calculate a universal health score.

**Documentation and issue tracker:** https://gitlab.com/bigfoot-open-source/open-content-health

== External services and privacy ==

Bigfoot Content Health does not require an external account or a Bigfoot-hosted service. Scan and finding data are stored in the site's own WordPress database.

**External HTTP link checks:** An authorized WordPress account with `manage_options` initiates a manual scan after a visible pre-scan notice. The WordPress server then contacts absolute HTTP/HTTPS link targets found in published pages and posts using WordPress safe HTTP requests. Each request includes a User-Agent identifying Bigfoot Content Health and its version; the destination may observe the originating server IP address, request time, target URL, and normal network/TLS metadata. Network intermediaries and the target host may retain their own logs under their policies.

The plugin sends HEAD requests. For certain responses it may make a separate limited GET request to classify the link. Redirect targets are classified from response headers without automatically following redirects. Server-to-server requests may have network, DNS or timeout failures.

The plugin does not intentionally transmit article bodies, reader identity, cookies or analytics telemetry to a Bigfoot service. URL paths and query parameters are part of the outbound request and may themselves contain personal or confidential information: administrators should review published link content and relevant site privacy notices before running scans. No anonymity or GDPR-compliance guarantee is made.

Locally stored information includes finding records and statuses (Open, Accepted and Resolved), scan progress and checkpoints, Last Scan, and Reviewed post metadata. Uninstallation removes plugin-owned options, staging data and Reviewed metadata without removing posts or pages.

== Installation ==

1. Upload the v0.7.0 plugin ZIP via **Plugins → Add New → Upload Plugin**.
2. Activate Bigfoot Content Health on WordPress 6.4 or newer with PHP 8.0 or newer.
3. Open **Content Health** in the WordPress administration menu.
4. Accounts with `edit_pages` may view the editorial inventory and scan status. An account with `manage_options` must start, continue or cancel a site-wide recheck. Review the Findings and All Content views.
5. Accounts with `edit_pages` and `edit_post` permission for the respective content may accept its finding or mark it Reviewed. Recheck after editorial changes.

= Updating from v0.1.0-rc.1 =

Back up the WordPress database and plugin installation first. Finish or cancel any running scan before replacing plugin files. Install v0.7.0 over the existing plugin without uninstalling it. The upgrade imports existing findings and Last Scan into the published snapshot and preserves existing Reviewed metadata. Verify the inventory, statuses, Reviewed dates and Last Scan after updating. A rollback is supported only through the documented controlled offline preparation; do not hot-downgrade during an active scan.

== Frequently Asked Questions ==

= Does the plugin calculate a site-wide score? =

No. It shows actionable findings, editorial priority and review state.

= Does it automatically change content? =

No. The editor decides whether and how to revise content. Accepted findings remain outside the Open workload.

= Does a scan happen in the background on a schedule? =

No. Scans are initiated manually and processed in bounded steps. An account with `manage_options` may continue or cancel a scan. The interface supports a JavaScript progress view and a manual continuation path.

= Are old blog posts automatically treated as broken? =

No. Current and Historical represent different editorial contexts. A historical post can remain valuable even when old.

= Is there an editorial review history? =

No. Bigfoot Content Health stores the Reviewed state/date. A multi-entry review history, acceptance audit trail and actor attribution are not included.

= Will link checking contact external servers? =

Yes, when an account with `manage_options` initiates a scan and published content contains eligible HTTP/HTTPS links, including internal and external website URLs. See **External services and privacy**.

= What are the scale and rollback limits? =

Independent controlled CI tests covered inventories up to 10,000 published items; this is not a guarantee for every host, network or plugin combination. Scan staging and final publication require sufficient database and PHP resources. Rollback requires the documented controlled offline procedure and must not interrupt an active scan.

== Changelog ==

= 0.7.0 =
* First public-version candidate of Bigfoot Content Health, pending WordPress.org review; not yet publicly released.
* Carries forward the editorial governance features documented for the earlier 0.2.0 submission candidate.
* Uses WordPress-managed inline admin scan scripts and native WordPress language packs for German translations when available.

= 0.2.0 =
* Pre-public WordPress.org first-review submission candidate (submitted 17 December 2026); not a public release.
* Manual resumable batched scan execution with progress, continue, cancel, checkpoints and coverage validation.
* Atomic publication of completed findings and Last Scan; retained Open, Accepted, Resolved and Reviewed semantics.
* Bounded external link checks, including HEAD/GET fallback, and preserved Current/Historical editorial context.
* Concurrent first-write CAS and snapshot-initialization fixes verified by independent regression.
* English administration and German localization via an installed WordPress language pack, with upgrade and controlled rollback support.
* Separate editorial (`edit_pages` and per-content `edit_post`) from site-wide scan (`manage_options`) permissions, with an explicit pre-scan network-privacy notice (English by default; German when the WordPress language pack is installed).

= 0.1.0-rc.1 =
* Historical internal release candidate: editorial inventory, findings, lifecycle and Reviewed states; no public 0.1.0 release.
