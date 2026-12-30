<a href="https://cloudprint.me/"><img src="https://raw.githubusercontent.com/cloudprint-me/.github/main/assets/logo.svg" alt="CloudPrint" width="56" height="56"></a>

# CloudPrint for OpenCart

[![CI](https://github.com/cloudprint-me/cloudprint-opencart/actions/workflows/ci.yml/badge.svg?branch=main&event=push)](https://github.com/cloudprint-me/cloudprint-opencart/actions/workflows/ci.yml?query=branch%3Amain) [![PHP 8.1+](https://img.shields.io/badge/PHP-8.1%2B-777BB4?logo=php&logoColor=white)](https://www.php.net/) [![License: GPL v3 or later](https://img.shields.io/badge/license-GPL--3.0--or--later-blue.svg)](https://github.com/cloudprint-me/cloudprint-opencart/blob/main/LICENSE)

Preview an A4 packing slip on the OpenCart order page and send that exact PDF to a warehouse printer. Each store can use its own CloudPrint account, printer and print language.

Direct connections to CloudPrint aren’t available yet. You can preview PDFs, but you’ll need a connector to print.

[Store setup](https://github.com/cloudprint-me/cloudprint-opencart/blob/main/docs/store.md) · [Documentation](https://cloudprint.me/docs/) · [Account](https://my.cloudprint.me/) · [Changelog](https://github.com/cloudprint-me/cloudprint-opencart/blob/main/CHANGELOG.md)

![OpenCart sends the PDF to CloudPrint. CloudPrint Agent delivers it to the selected printer.](https://raw.githubusercontent.com/cloudprint-me/.github/main/assets/print-flow.jpg)

## Install

You need **OpenCart 3.0.5.1**, **PHP 8.1+**, MySQL and a CloudPrint account. Check the [server requirements](https://github.com/cloudprint-me/cloudprint-opencart/blob/main/docs/store.md#server-requirements).

Build the installer with Git and Docker. If you already have the source, run the two Docker commands from its root. The build tests sample PDFs locally without a store account or printer.

```sh
git clone --depth 1 https://github.com/cloudprint-me/cloudprint-opencart.git
cd cloudprint-opencart
docker build -t cloudprint-opencart-check dev
docker run --rm -v "$PWD:/repo" -w /repo cloudprint-opencart-check sh tests/package.sh
```

1. Ask your operator for the connector’s HTTPS address. Set `CPOC_PUBLIC_URL` in the store’s PHP environment and reload the PHP workers.
2. In **Extensions → Installer**, upload `dist/cloudprint-opencart3.ocmod.zip` without extracting it.
3. Go to **Extensions → Extensions**, select **Modules**, install **CloudPrint · Packing slip (PDF)** and open its settings.

## Connect a store

1. [Connect CloudPrint Agent](https://cloudprint.me/docs/getting-started/) on the computer that can already print to your A4 printer.
2. Select the store in OpenCart. Choose **Connect CloudPrint** and follow the prompts to approve access.
3. Select a printer and click **Save printer**. Choose a language and click **Save print language**.

![Install CloudPrint Agent, link the computer to your account and select a printer.](https://raw.githubusercontent.com/cloudprint-me/.github/main/assets/agent-setup.jpg)

## Preview and print

In **Sales → Orders**, view a sample order with a shipping method. Choose **CloudPrint · Packing slip** and check the PDF. You can stop here without sending a job.

To send one copy of the PDF, check **Printer for this job** and click **Print packing slip** once. **Test print** in the module settings sends a real test page without order data.

A job ID confirms acceptance by CloudPrint. Check your [account](https://my.cloudprint.me/) and the printer before retrying. After a timeout, reopen the same order as the original user. A pending job keeps its PDF, printer and idempotency key. **Print again** creates a new job.

[Help with errors and retries](https://github.com/cloudprint-me/cloudprint-opencart/blob/main/docs/store.md#errors-and-retries) · [Issues](https://github.com/cloudprint-me/cloudprint-opencart/issues) · [Security](https://github.com/cloudprint-me/.github/blob/main/SECURITY.md)

## License

Copyright © 2026 CAR SOLUTIONS NETWORK SPÓŁKA Z OGRANICZONĄ ODPOWIEDZIALNOŚCIĄ

The original module, build tools and tests are licensed under [GPL version 3 or later](https://github.com/cloudprint-me/cloudprint-opencart/blob/main/LICENSE). See [third-party notices](https://github.com/cloudprint-me/cloudprint-opencart/blob/main/upload/system/library/cloudprint/THIRD_PARTY_NOTICES.txt) and the [Onest font license](https://github.com/cloudprint-me/cloudprint-opencart/blob/main/upload/admin/view/javascript/cloudprint/Onest-OFL.txt).
