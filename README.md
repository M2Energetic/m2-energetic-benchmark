# Magento 2 Energetic Benchmark

![Magento 2 Energetic](media/M2Energetic.png)

Magento 2 optimization operating at the SQL level.

Flat lists of SQL queries for a page view are parallelized, and the entire batch of parallelized queries is executed at the beginning of the request.

## Requirements

- PHP 7.1–8.5+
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

Run both commands from the Magento root. First, generate the Vegeta target files from previously collected samples. `max-urls` is the positive maximum number of product URLs to generate per product type per store. Higher `max-urls` parameter makes benchmark run for longer time. Then run the benchmark using those target files:

```bash
bin/magento energetic-benchmark:generate-targets <max-urls>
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
