# Magento 2 Energetic Benchmark

![Magento 2 Energetic](media/M2Energetic.png)

Magento 2 optimization operating at the SQL level.

Flat lists of SQL queries for a page view are parallelized, and the entire batch of parallelized queries is executed at the beginning of the request.

## Requirements

- PHP 8.2–8.5+
- Go and [Vegeta](https://github.com/tsenart/vegeta)

## Compatibility

- Magento Open Source / Commerce 2.4.6–2.4.10+
- MageOS 3.0.0–4.0.0+
- Hyva
- [Opengento FrankenPHP](https://github.com/opengento/magento2-frankengento)
- [MageOS Labs module worker mode](https://github.com/mage-os-lab/module-worker-mode)

## Installation

From your Magento root directory, run:

```bash
composer require pcode/m2-energetic-benchmark
bin/magento module:enable PCODE_M2EnergeticBenchmark
bin/magento setup:upgrade
bin/magento cache:flush
```

## Configuration

This Magento module doesn't expose configurable options.

## Benchmarking

For reliable results, run the benchmark on a quiet machine with no CPU-intensive tasks and low I/O activity.

Run both commands from the Magento root. `max-urls` is the positive maximum number of product URLs to generate per product type per store. Higher `max-urls` makes the benchmark run longer. By default, generate targets from explicit product paths or automatically selected products; use `--use-samples` to retain the workflow based on previously collected samples:

```bash
bin/magento energetic-benchmark:generate-targets <max-urls>
```

For explicit products, provide a store ID and one or more repeatable request paths. Use `--auto` instead of `--path` to select products automatically. Hyva stores and their customer IDs use the corresponding `--hyva-*` options. Guest and cold/hot variations are enabled by default; the `--exclude-*` options can disable them. The command saves these benchmark settings to `var/energetic/benchmark/metadata.txt` and does not overwrite Collector samples. When `samples.txt` is absent, the runner reads that metadata file; when samples are present, they remain authoritative. Customer targets are opt-in in the runner, so use `--include-customer-targets` when guest targets were excluded.

Different examples of options passed to this command:

```bash
bin/magento energetic-benchmark:generate-targets 3 --store-id=1 --path=product-one.html --path=product-two.html
bin/magento energetic-benchmark:generate-targets 3 --store-id=1 --auto --customer-id=12 --exclude-guest-variation
bin/magento energetic-benchmark:generate-targets 3 --use-samples
```

```bash
php vendor/pcode/m2-energetic-benchmark/benchmark/run_benchmark.php
```

The benchmark requires the Vegeta CLI (`attack`, `report`, and `encode`) and system `curl`. The CI benchmark uses Vegeta `12.12.0`. To install that pinned release on Linux x86_64 into `~/.local/bin`:

```bash
VEGETA_VERSION=12.12.0
VEGETA_ARCHIVE="vegeta_${VEGETA_VERSION}_linux_amd64.tar.gz"
VEGETA_ARCHIVE_PATH="$HOME/.cache/$VEGETA_ARCHIVE"
VEGETA_URL="https://github.com/tsenart/vegeta/releases/download/v${VEGETA_VERSION}/${VEGETA_ARCHIVE}"
VEGETA_SHA256=e7ce26c8fa4b9e1a3668aa7f82a4d77fca6a6d955f8dd5e843816115cc568450

mkdir -p "$HOME/.cache" "$HOME/.local/bin"
curl --fail --location "$VEGETA_URL" --output "$VEGETA_ARCHIVE_PATH"
printf '%s  %s\n' "$VEGETA_SHA256" "$VEGETA_ARCHIVE_PATH" | sha256sum --check
tar -xzf "$VEGETA_ARCHIVE_PATH" -C "$HOME/.local/bin" vegeta
export PATH="$HOME/.local/bin:$PATH"
vegeta -version
```

On macOS, install Vegeta with Homebrew:

```bash
brew install vegeta
```

## Questions And Answers

1. I have the query cache enabled in the database, but I don't see any performance improvement in the benchmark.

The query cache is invalidated whenever a table is written to, which can happen frequently in production. Also, if you use Galera in production, the query cache cannot be enabled there. With high concurrency, the query cache can even reduce overall system performance due to lock contention. Disabling the query cache is recommended when running the benchmark locally.
