# Internal Link Opportunity Finder

A free WordPress tool that finds published articles where a link to a specific page could help the reader. Enter the blog section URL, destination URL, and preferred anchor text. The tool discovers articles, shows the best matching passage in each one, and groups posts that already link to the destination.

## Install and preview

1. Install the plugin ZIP on WordPress 6.5 or later. PHP 8.2 or later needs cURL, DOM, mbstring, DNS, and zlib. MySQL or MariaDB must support named locks.
2. Create a draft page named **Internal Link Opportunity Finder** and add the shortcode `[alok_internal_link_opportunity_finder]`. On AlokBlog, nest it under **Tools**.
3. Preview the page while signed in as an administrator. Confirm that scheduled jobs run and the site stays responsive. If WP-Cron stalls, use your host’s scheduler to run WordPress cron and repeat the preview checks before launch.
4. Publish the page and enable **Allow visitors to run scans** in **Settings → Internal Link Finder**. Add its link to your Tools page.

The contextual handoff on AlokBlog fills in the two URL fields used by the Backlink Placement Analyzer. The user submits that analyzer form separately.

## How the scan works

The WordPress server reads public pages and respects robots.txt. A scan covers up to 3,000 article URLs in the selected blog section. New results appear as the server reads and ranks posts. Large or rate-limited sites can take a long time. Coverage is shown with each report.

Article data is reused for seven days. Individual reports are available for one day. The plugin limits new jobs globally and per visitor. No paid service is required. The plugin works with public HTML and sitemaps. JavaScript-only content, sign-in screens, and blocked pages may reduce coverage.

## Run the checks

Activate the plugin in a disposable WordPress install with `WP_ENVIRONMENT_TYPE` set to `local`. Run `php tests/wordpress.php /path/to/wp-load.php` to exercise the database, parser, and ranked reports with a 3,000-post fixture.
