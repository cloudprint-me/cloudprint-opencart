# OpenCart store setup

You can preview a packing slip before connecting a printer. To send a job, you’ll need a CloudPrint account, the connection service address and a computer running CloudPrint Agent.

## Server requirements

| Component | What to check |
| --- | --- |
| Store | [OpenCart 3.0.5.1](https://github.com/opencart/opencart/releases/tag/3.0.5.1) with a writable OpenCart cache directory |
| PHP | 8.1 or later with calendar, cURL, DOM, GD, iconv, mbstring, PDO with SQLite, ZIP and zlib enabled for the web server |
| MySQL | InnoDB, permission to create tables during installation and access to `GET_LOCK` and `RELEASE_LOCK` to coordinate concurrent print requests |
| Uploads | Allow the built ZIP through PHP and the web server. For example, set `upload_max_filesize=64M` and `post_max_size=65M`. |

### Build the ZIP

Run the [Docker commands](https://github.com/cloudprint-me/cloudprint-opencart#install) in a POSIX shell on your workstation. The build downloads PHP dependencies, fonts and license notices. It verifies the checksums of the fonts and notices, renders A4 samples in all 14 interface languages from the packaged code and checks the contents and SHA-256 digest of the ZIP.

Upload only `dist/cloudprint-opencart3.ocmod.zip`. It includes the PDF libraries and fonts. Keep `SHA256SUMS` from the build if you need to verify the file after transfer. A GitHub source archive cannot be installed directly in OpenCart.

### Set up sign-in

Ask your integration operator for the HTTPS address of the connection service. If you need help finding it, contact [CloudPrint support](mailto:support@cloudprint.me). The service runs separately from the store.

Set `CPOC_PUBLIC_URL` in the environment of the PHP workers serving OpenCart. Use the service’s base URL without a query string or fragment. Reload the workers after changing it. Setting it only in a terminal won’t change a running store.

The admin URL and `HTTPS_CATALOG` must use the same scheme, host and port. Keep JavaScript enabled. When using the connection service, complete sign-in in the tab where you started. In a multi-store installation, repeat the connection and printer selection for each store.

### Custom CloudPrint addresses

By default, the module uses `https://public-api.cloudprint.me` for the API and `https://my.cloudprint.me` for sign-in. Only change these addresses if your integration operator provides custom endpoints. Set `CPOC_API_URL` and `CPOC_ACCOUNT_URL` in the PHP environment to match the connection service. Use HTTPS with a host and optional port. Omit credentials, paths, query strings and fragments.

Check pending jobs and disconnect each store before changing the addresses. Reload PHP and connect each store again. Existing connections stop working if the addresses change. To retry a pending job, restore the original addresses and use the original account.

### Give staff access

In **System → Users → User Groups**, edit the appropriate group.

- To preview and print, grant **Access Permission** for `sale/order` and `extension/module/cloudprint`.
- To manage the connection, default printer and print language, also grant **Modify Permission** for `extension/module/cloudprint`.

## Check a sample order

1. Choose an order with sample data, a shipping method and two units of a product that still exists in the catalog. Pickup works if the order has a pickup shipping method.
2. In **Sales → Orders**, open **View** and choose **CloudPrint · Packing slip**. Check the quantity, product options and shipping address. Use **Open PDF file** to inspect the full page. Neither action submits a print job.
3. For an optional paper check without customer data, open the module settings, confirm the saved printer and choose **Test print** once. This sends a real A4 test page.
4. To send the order, return to its preview, verify **Printer for this job** and choose **Print packing slip** once. This sends one copy of the displayed PDF. Choosing a different printer here leaves the store default unchanged.

### How the PDF is rendered

Dompdf runs on the store server and uses OpenCart’s `sale/order_shipping.twig` packing slip with local fonts. Ar-PHP shapes Arabic text. Text, tables and basic inline styles are supported. Images must be JPEG or PNG files in `image/catalog`, up to 1 MiB and 8 megapixels each. External resources, scripts and embedded pages are blocked.

**Language** changes the module interface. **Print language** uses the installed OpenCart admin translations for `sale/order.php`. Choose **Store language** to follow the storefront default. If the language pack is missing, the module falls back to English. Check the language code above the PDF.

## Errors and retries

| What you see | What to do |
| --- | --- |
| No CloudPrint button | Check that the module is installed and the user group has both access permissions. |
| No printers | Check the selected store and connected account. Verify that [CloudPrint Agent](https://cloudprint.me/docs/getting-started/) is linked to that account. |
| No shipping method or a missing product | Check the order and catalog. OpenCart needs a shipping method and a catalog entry for each item to build the complete slip. |
| Expired preview | Reopen the order and review the PDF again. A preview lasts 30 minutes and belongs to the user, order, store and connection that created it. |
| CloudPrint rejected the first submission | Reopen the preview after correcting the document or choose another available printer. If a reprint was rejected, the order still shows the previous job ID. |
| Timeout or missing confirmation | Check the [CloudPrint account](https://my.cloudprint.me/) and printer first. If you still need to retry a pending job, reopen the same order as the original employee in the same store and account. Use **Print packing slip**. The module reuses the saved PDF, printer and idempotency key even if the order has changed. |
| A job ID appears but no page comes out | Check that job in CloudPrint and inspect the printer queue. The ID confirms acceptance by CloudPrint. Use **Print again** only when you want a separate job. |

If another employee started the pending job, ask them to retry it. A rejected retry can follow a successful first attempt. If the original printer is unavailable, check the job with [support](mailto:support@cloudprint.me) before sending another copy. Keep customer data, PDFs and admin URLs out of public issues.

## Disconnect or reinstall

To disconnect a store, open **Manage account → Disconnect store** in that store’s settings. Do this for each store before removing the module if you want to end all connections.

Uninstalling the module removes the order button and keeps store settings, receipts and pending jobs. Protect the database and its backups because they contain connection credentials and order PDFs. After reinstalling, grant staff permissions again.

[CloudPrint troubleshooting](https://cloudprint.me/docs/troubleshooting/) · [Report an issue](https://github.com/cloudprint-me/cloudprint-opencart/issues) · [Security](https://github.com/cloudprint-me/.github/blob/main/SECURITY.md)
