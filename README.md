# Catalogue Photos for WooCommerce

Install the plugin ZIP through **Plugins → Add New Plugin → Upload Plugin**,
then activate it and open **WooCommerce → Catalogue photos**. The plugin uses
WordPress 6.5 or later, PHP 8.2 or later, WooCommerce and its Action Scheduler.
Image processing uses PHP GD with PNG and WebP support. Saving an OpenAI key
in the dashboard uses PHP Sodium.

## Configure a site

In **Settings**, connect a project key and set the daily budget, monthly
budget and request quota. **Usage** reports estimated charges and reserved
budget. The credit snapshot is entered from OpenAI Billing. Use a key with
Models read and Images edit access. Saving a replacement key verifies it before
it takes effect. Jobs requested under an older connection need a fresh request.
Choose a Sunburst or Flare image model in **OpenAI connection**. New requests
and batches use the selected model. Queued work keeps the model it started with.
Dates in the dashboard use DD/MM/YYYY, including the credit expiry field.

New sites start with **Standard catalogue studio** and a white background.
Under **Global studio style**, choose a profile, set a background colour or
transparency, and enter site-wide instructions. The bakery profile preserves portions,
pastry layers and packaging. The SiDROC profile includes guidance for labels,
readouts and product accessories.

You can also upload a studio guide as UTF-8 text, Markdown or a Word document
(`.txt`, `.md`, or `.docx`, up to 8,000 characters of text). The plugin stores
the extracted text and filename in the site's database. New studio generation
requests include the guide. **Rules** shows the effective studio prompt alongside
the scanner's size and background checks. Scanner thresholds are built into the plugin.
You can add extra instructions for one photo during review.

The export centres the subject on a 2,000 × 2,000 PNG, fits its longest side
to 85% of the canvas and applies the selected background. Each queued generation
keeps the settings it started with. Previously approved media keep their original pixels.

You can provide credentials in private WordPress configuration with
`CATALOGUE_PHOTOS_OPENAI_API_KEY`. Recommended background removal uses the
configured OpenAI connection when a dedicated service is unavailable. To use a dedicated service, set
`CATALOGUE_PHOTOS_PHOTOROOM_API_KEY` or configure a compatible worker with
`CATALOGUE_PHOTOS_CUTOUT_WORKER_URL` and `CATALOGUE_PHOTOS_CUTOUT_WORKER_KEY`.
Existing SiDROC constants and saved settings continue to work.

## Process products

Start with a catalogue scan to populate recommendation filters. Use
**Needs attention** to find outstanding photos. Use **Exclude recommendations**
to hide one or more statuses, such as live replacements, from the list and
bulk runs.
Select individual products, use the table checkbox for the current page, or
select all matching products across pages. The selection count shows the
number of products in scope. Use **Generate studio drafts (paid)** for studio
photos of the selected products, or **Generate studio draft** for a single image.
**Process recommendations** queues resizes, background removal
and studio drafts according to each source photo's recommendation. OpenAI
quotas and budgets apply to studio drafts and OpenAI background removal. Results appear for review before
publication. Use **Batches** to track progress, resume paid work or approve
ready drafts together.
Select **View failed photos** in the batch summary to see the exact requests and
their recorded errors.

In **Jobs → Ready for review**, compare original and draft thumbnails and
apply bulk review actions. **Preview on product page** opens a private
storefront comparison. Use **Restore original** to switch a published
replacement back to the source photo. A changed source invalidates its previous
storefront selection. Identical files can reuse completed drafts.

Pending image bytes are stored in the job until approval. Once the storefront
selection succeeds and the published Media Library original matches the draft
byte for byte, the job keeps its attachment ID and releases the duplicate bytes.
Previews and reuse then read the approved file. Back up the database and uploads
together. Earlier jobs keep their stored drafts until individually approved again.

In the WooCommerce product editor, open **Product data → Catalogue photos**
to compare source and storefront images. Use the move controls and
**Save storefront order** to arrange the storefront gallery. New source
images are appended to the saved order.

Automatic processing can scan when product images change and can queue
recommended local resizes. An hourly scan catches changes missed by WordPress
hooks. OpenAI work starts from a photo request or a batch you run.
WooCommerce Action Scheduler runs requests in the background. If local
loopback cron is unavailable, run `wp action-scheduler run --group=sidroc-catalog-photos`
for that site's queue. Check the job and provider usage before retrying a
generation that timed out.

Administrators can open **Diagnostics** or follow the link from a generation
job. Filter by request ID, status or last recorded step. The timeline includes
request IDs, timings, response status and draft storage. The plugin records
these steps for studio requests processed after the update.

### Run studio generation through server cron

If the site's web PHP runtime cannot finish studio generation, schedule
`wp --path=/path/to/wordpress catalogue-photos work` every minute through the
host's cron service. Run the command once to check in, then route new photo
requests to it with `wp option update sidroc_catalog_photo_cli_worker 1`.
The worker advances manual scans, queues photo jobs, and processes approvals.
It runs one queued photo request per check-in.
Diagnostics shows the last check-in. Catalogue resizes and dedicated
cutouts can use WooCommerce when the server worker is unavailable. To switch new requests back to
WooCommerce, delete the option. Keep the scheduled command until any
previously queued server jobs finish.

## Storefront integration

Approved attachments and gallery order are applied through standard
WooCommerce image getters. The private preview supports WooCommerce's standard
classic gallery and product gallery block. A custom storefront that renders an
original attachment ID directly can resolve the approved ID at render time.

```php
$display_id = apply_filters('catalogue_photos_display_id', $original_id);
echo wp_get_attachment_image($display_id, 'woocommerce_single');
```

Save the source attachment ID in product data and use the display ID for
storefront output. The plugin retains its data when deactivated.

For private draft comparisons in a custom product gallery, call
`apply_filters('catalogue_photos_preview_gallery_html', '')` before rendering
the gallery. A non-empty result contains the authorized comparison image.


## Install and update

Download the **catalogue-photos.zip** asset from the
[latest release](https://github.com/ATX-Digital/catalogue-photos/releases/latest).
Upload it in WordPress under **Plugins → Add New Plugin → Upload Plugin**.
For an earlier site-specific copy, choose **Replace current with uploaded**.

Once installed, WordPress checks tagged GitHub releases through the normal plugin
update screen. Use **Plugins → Catalogue Photos → Check for updates** to check
immediately. A public repository works without credentials. If the repository
becomes private, configure `CATALOGUE_PHOTOS_GITHUB_TOKEN` in the server
environment or `wp-config.php` on each site. A fine-grained GitHub token with
read-only **Contents** permission on this repository is sufficient.

## Publish a release

Update the version in `catalogue-photos.php`, commit the change, then push a
matching tag such as `v1.1.0`. The repository workflow checks the PHP files and
builds the installable ZIP as a release asset. To build the same ZIP locally,
run `python3 tools/build-release.py dist/catalogue-photos.zip v1.1.0` using
the current version.
