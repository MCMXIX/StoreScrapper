# Catalog scraper

## Run a first batch

Install Composer and PHP 8.3 or later in the 8.x series with PDO SQLite enabled. From a fresh checkout, run the following commands.

```bash
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
```

Use `DB_CONNECTION=sqlite` in `.env`. For an existing installation, keep its environment file, application key, and database.

Download the child sitemaps listed in the [store sitemap index]({given_site_address}/sitemap_index.xml) and decompress the `.xml.gz` files. Pass the resulting local XML files to discovery. For example, if they are in `/tmp`, run:

```bash
php artisan scrape:discover /tmp/sitemap_0.xml /tmp/sitemap_1.xml
php artisan scrape:batch --limit=5
php artisan scrape:status
php artisan scrape:export
```

Discovery imports unique candidate URLs. The sitemap also includes pages such as the homepage, so its URL count can exceed the product count. The batch processes up to five pending pages. The final command exports saved products to an XLSX file and prints its path under `storage/app/private/exports/`.

## Crawl the catalog

For a larger crawl, enqueue a bounded set of pending URLs and start one worker on the scraping queue. Enqueue more pages as needed. The fetcher spaces requests to the same store, and the queue listener runs each job in a fresh PHP process.

```bash
php artisan scrape:enqueue --limit=500
php artisan queue:listen database --queue=scraping --timeout=180 --tries=1
```

Run `php artisan scrape:status` in a second terminal to see progress and recent errors. To inspect saved HTML for one previously fetched URL, run `php artisan scrape:inspect "PRODUCT_URL" --cached`. To reprocess that tracked product from its saved response, use `php artisan scrape:process "PRODUCT_URL" --cached`.

If a worker stopped while processing a page, confirm that the job has ended, then use `php artisan scrape:recover PAGE_ID` to return it to pending. For failed URLs that may be non-product pages, preview classifications with `php artisan scrape:reconcile-non-products`. Add `--apply` to save confirmed classifications.

## Export format

| Dataset | Columns in export order |
| --- | --- |
| `products` | item_number, title, price, shipping_cost, condition, quantity_available, brand, part_number, other_item_specifics, description, product_url, image_urls |
| `compatible_devices` | item_number, brand, device_number, model, type |

Each device row carries its parent product’s `item_number`. Identifiers and numeric values are exported as text to preserve leading zeros. Image URLs are separated by `|`, and additional item specifics are serialized as JSON. Products without a compatibility list still get a product row. The current adapter leaves condition, quantity available, and part number blank. Shipping cost comes from the displayed store text.

## Publish to Google Sheets

The XLSX export produces one workbook with two tabs. For the full catalog, the Google exporter creates one master product spreadsheet and as many device spreadsheets as the saved export plan requires. Each product’s device rows stay together. Clicking its linked item number opens the matching device range. Products with zero devices have a plain item number.

1. Enable the Google Drive and Sheets APIs in your Google Cloud project. Create a desktop OAuth client and save its downloaded credentials as `storage/app/private/google/oauth-client.json`.
2. Set `GOOGLE_DRIVE_EXPORT_FOLDER_ID` to the destination folder ID and `GOOGLE_SHEETS_SPREADSHEET_ID` to the spreadsheet ID used to identify this export. Keep that ID consistent when resuming. The exporter records the generated master and device workbook IDs separately.
3. Run `php artisan scrape:authorize-drive` and follow the sign-in link using an account with access to the folder. Keep the OAuth client file and generated token private.
4. Run a limited export, then resume the same run to finish.

```bash
php artisan scrape:export-google --limit=100
php artisan scrape:export-google
```

The exporter checkpoints after each successful batch of device rows, product rows, and links. A limited run pauses when more products remain. After an interruption, rerun the command with the same configuration. It resumes at the saved checkpoint and rewrites any partial batch at its planned row positions. For a 401 authentication error, restart the command so the client can refresh its token. If authorization still fails, run `php artisan scrape:authorize-drive` again and resume. Reviewers only need viewer access to the master and linked device files.

## Development

Artisan commands live in `app/Console/Commands`. Fetching, discovery, parsing, and storage live in `app/Services/Scraping`. The Ersatzteil-Lager adapter contains the store-specific selectors. To support another store, start with `Contracts/StoreAdapter.php` in that directory, implement the new adapter, and wire it into the scraper and discovery flow. A future UI can call the same services. XLSX writing and Google Sheets planning, batching, and checkpointing live in `app/Services/Exports`.

Run the test suite with `php artisan test`.
