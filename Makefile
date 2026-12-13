.PHONY: test test-all test-benchmark

PHP ?= php

test: test-benchmark

test-all: test

test-benchmark:
	$(PHP) benchmark/run_benchmark_test.php
