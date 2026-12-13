<?php

declare(strict_types=1);

namespace PCODE\M2EnergeticBenchmark\Console\Command;

use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\UrlInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PCODE\M2Energetic\Api\CollectMetadataInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Api\UrlRequesterMetadataInterface;
use PCODE\M2Energetic\Model\Registry as EnergeticRegistry;
use PCODE\M2Energetic\Provider\AutoProductsProvider;
use PCODE\M2Energetic\Provider\CustomerCookieProvider;
use PCODE\M2Energetic\Provider\ProductLinkProductIdsProvider;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class GenerateTargetsFilesCommand extends Command
{
    private const COMMAND_NAME = 'energetic-benchmark:generate-targets';
    private const ARGUMENT_MAX_URLS = 'max-urls';
    private const OPTION_FULL_ACTION_NAME = 'full-action-name';
    private const OPTION_SEED = 'seed';

    /**
     * @var State
     */
    private $appState;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var ObjectManagerInterface
     */
    private $objectManager;

    /**
     * @var EnergeticRegistry
     */
    private $energeticRegistry;

    public function __construct(
        State $appState,
        StoreManagerInterface $storeManager,
        ObjectManagerInterface $objectManager,
        EnergeticRegistry $energeticRegistry,
        ?string $name = null
    ) {
        parent::__construct($name);
        $this->appState = $appState;
        $this->storeManager = $storeManager;
        $this->objectManager = $objectManager;
        $this->energeticRegistry = $energeticRegistry;
    }

    protected function configure(): void
    {
        $this->setName(self::COMMAND_NAME)
            ->setDescription('Generate Vegeta targets from collected sample metadata');

        $this->addArgument(
            self::ARGUMENT_MAX_URLS,
            InputArgument::REQUIRED,
            'Maximum number of product URLs to select per product type and store'
        );
        $this->addOption(
            self::OPTION_FULL_ACTION_NAME,
            null,
            InputOption::VALUE_REQUIRED,
            'Full action name used to locate samples.txt',
            CollectMetadataInterface::FULL_ACTION_NAME_CATALOG_PRODUCT_VIEW
        );
        $this->addOption(
            self::OPTION_SEED,
            null,
            InputOption::VALUE_REQUIRED,
            'Optional integer seed for reproducible pseudo-random product selection'
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $maxUrls = $this->parseMaxUrls($input->getArgument(self::ARGUMENT_MAX_URLS));
            $fullActionName = (string) $input->getOption(self::OPTION_FULL_ACTION_NAME);
            if (!in_array($fullActionName, CollectMetadataInterface::SUPPORTED_FULL_ACTION_NAMES, true)) {
                throw new \InvalidArgumentException('Unsupported full action name: ' . $fullActionName);
            }
            $seed = $this->parseSeed($input->getOption(self::OPTION_SEED));
            $samplesInfo = $this->readSamplesInfo($fullActionName);
            $this->validateSamplesInfo($samplesInfo);

            try {
                $this->appState->setAreaCode(UrlRequesterMetadataInterface::AREA_FRONTEND);
            } catch (LocalizedException $exception) {
                // The frontend area is already set.
            }

            // These providers assert collect mode when constructed, so resolve them only
            // after setting the registry state used by the target-generation workflow.
            $this->energeticRegistry->set(RegistryMetadataInterface::IS_COLLECT, true);
            $this->energeticRegistry->set(
                RegistryMetadataInterface::COLLECT_FULL_ACTION_NAME,
                $fullActionName
            );

            /** @var AutoProductsProvider $autoProductsProvider */
            $autoProductsProvider = $this->objectManager->get(AutoProductsProvider::class);
            /** @var ProductLinkProductIdsProvider $productLinkProductIdsProvider */
            $productLinkProductIdsProvider = $this->objectManager->get(ProductLinkProductIdsProvider::class);
            /** @var CustomerCookieProvider $customerCookieProvider */
            $customerCookieProvider = $this->objectManager->get(CustomerCookieProvider::class);

            $targetGroups = $this->generateTargets(
                $autoProductsProvider,
                $productLinkProductIdsProvider,
                $customerCookieProvider,
                $samplesInfo,
                $maxUrls,
                $seed,
                $output
            );
            if ([] === $targetGroups['guest'] && [] === $targetGroups['customer']) {
                throw new RuntimeException('No product URLs found.');
            }

            $targetsDirectory = BP . '/var/energetic/benchmark';
            if (!is_dir($targetsDirectory)
                && !@mkdir($targetsDirectory, 0755, true)
                && !is_dir($targetsDirectory)
            ) {
                throw new RuntimeException('Failed to create directory: ' . $targetsDirectory);
            }

            foreach (['guest', 'customer'] as $group) {
                if ([] === $targetGroups[$group]) {
                    continue;
                }

                $targetsFile = $targetsDirectory . '/targets_' . $group . '.txt';
                if (false === file_put_contents($targetsFile, implode("\n", $targetGroups[$group]))) {
                    throw new RuntimeException('Failed to write targets file: ' . $targetsFile);
                }
                $output->writeln(sprintf(
                    'Wrote %d targets to %s',
                    count($targetGroups[$group]),
                    $targetsFile
                ));
            }
        } catch (\Throwable $exception) {
            $output->writeln('<error>' . $exception->getMessage() . '</error>');
            return 1;
        }

        return 0;
    }

    private function parseMaxUrls($value): int
    {
        $value = (string) $value;
        if (!ctype_digit($value)
            || (int) $value <= 0
        ) {
            throw new \InvalidArgumentException('max-urls must be a positive integer.');
        }

        return (int) $value;
    }

    private function parseSeed($value): ?int
    {
        if (null === $value) {
            return null;
        }

        $value = (string) $value;
        if (!preg_match('/^-?\d+$/', $value)) {
            throw new \InvalidArgumentException('--seed must be an integer.');
        }

        return (int) $value;
    }

    /**
     * @return array{
     *     product_types: string[],
     *     product_ids: int[],
     *     store_id: int|null,
     *     hyva_store_id: int|null,
     *     customer: bool,
     *     customer_id: int|null,
     *     hyva_customer_id: int|null,
     *     guest: bool,
     *     cold_requests: bool,
     *     hot_requests: bool
     * }
     */
    private function readSamplesInfo(string $fullActionName): array
    {
        $relativePaths = [
            CollectMetadataInterface::OUTPUT_DIRECTORY . '/' . $fullActionName . '/samples.txt',
            CollectMetadataInterface::OUTPUT_DIRECTORY . '/hyva/' . $fullActionName . '/samples.txt',
        ];
        $samplesPath = null;
        $candidatePaths = [];
        foreach ($relativePaths as $relativePath) {
            $candidatePath = BP . '/var/' . $relativePath;
            $candidatePaths[] = $candidatePath;
            if (is_file($candidatePath)) {
                $samplesPath = $candidatePath;
                break;
            }
        }
        if (null === $samplesPath
            || !is_readable($samplesPath)
        ) {
            throw new RuntimeException(sprintf(
                'samples.txt not found or unreadable at [%s] - run bin/magento energetic-collector:collect-samples first.',
                implode(', ', $candidatePaths)
            ));
        }

        $info = [
            'product_types' => [],
            'product_ids' => [],
            'store_id' => null,
            'hyva_store_id' => null,
            'customer' => false,
            'customer_id' => null,
            'hyva_customer_id' => null,
            'guest' => false,
            'cold_requests' => false,
            'hot_requests' => false,
        ];
        $booleanKeys = ['customer', 'guest', 'cold_requests', 'hot_requests'];
        $contents = file_get_contents($samplesPath);
        if (false === $contents) {
            throw new RuntimeException('Could not read samples metadata: ' . $samplesPath);
        }

        foreach (preg_split('/\R/', $contents) as $line) {
            $line = trim($line);
            if ('' === $line) {
                continue;
            }
            $colonPosition = strpos($line, ':');
            if (false === $colonPosition) {
                continue;
            }
            $key = trim(substr($line, 0, $colonPosition));
            $value = trim(substr($line, $colonPosition + 1));

            if ('product_types' === $key) {
                $info['product_types'] = '' === $value
                    ? []
                    : array_values(array_filter(array_map('trim', explode(',', $value))));
                continue;
            }
            if ('product_ids' === $key) {
                $info['product_ids'] = '' === $value
                    ? []
                    : array_values(array_filter(array_map('intval', explode(',', $value))));
                continue;
            }
            if (in_array($key, ['store_id', 'hyva_store_id', 'customer_id', 'hyva_customer_id'], true)) {
                $info[$key] = '' === $value ? null : (int) $value;
                continue;
            }
            if (in_array($key, $booleanKeys, true)) {
                $info[$key] = 'yes' === strtolower($value);
            }
        }

        return $info;
    }

    private function validateSamplesInfo(array $samplesInfo): void
    {
        if ([] === $samplesInfo['product_types']) {
            throw new RuntimeException('samples.txt has no product_types - run energetic-collector:collect-samples first.');
        }
        if ([] === $samplesInfo['product_ids']) {
            throw new RuntimeException('samples.txt has no product_ids - run energetic-collector:collect-samples first.');
        }
        if ($samplesInfo['customer']
            && null === $samplesInfo['customer_id']
            && null === $samplesInfo['hyva_customer_id']
        ) {
            throw new RuntimeException(
                'samples.txt has "customer: yes" but no "customer_id" or "hyva_customer_id" - re-run energetic-collector:collect-samples '
                . 'with --customer-id to record the customer used during collect.'
            );
        }
        if (!$samplesInfo['guest'] && !$samplesInfo['customer']) {
            throw new RuntimeException('samples.txt has neither customer nor guest variation - nothing to benchmark.');
        }
    }

    /**
     * @param array $samplesInfo
     * @return array{guest: string[], customer: string[]}
     */
    private function generateTargets(
        AutoProductsProvider $autoProductsProvider,
        ProductLinkProductIdsProvider $productLinkProductIdsProvider,
        CustomerCookieProvider $customerCookieProvider,
        array $samplesInfo,
        int $maxUrlsPerProductType,
        ?int $seed,
        OutputInterface $output
    ): array {
        $targets = ['guest' => [], 'customer' => []];
        $requestNumber = 0;

        foreach ($this->storeManager->getStores(false) as $store) {
            if (method_exists($store, 'isActive') && !$store->isActive()) {
                continue;
            }

            $storeId = (int) $store->getId();
            if (!in_array($storeId, [$samplesInfo['store_id'], $samplesInfo['hyva_store_id']], true)) {
                continue;
            }

            $baseUrl = rtrim((string) $store->getBaseUrl(UrlInterface::URL_TYPE_WEB), '/');
            if ('' === $baseUrl) {
                continue;
            }

            $requestPaths = $this->fetchProductRequestPaths(
                $autoProductsProvider,
                $productLinkProductIdsProvider,
                $storeId,
                $samplesInfo['product_types'],
                $samplesInfo['product_ids'],
                $maxUrlsPerProductType,
                $seed,
                $output
            );
            if ([] === $requestPaths) {
                continue;
            }

            $customerCookieLine = null;
            if ($storeId === $samplesInfo['store_id']
                && $samplesInfo['customer_id']
            ) {
                $customerCookieLine = $this->obtainCustomerCookieLine(
                    $customerCookieProvider,
                    $store,
                    (int) $samplesInfo['customer_id']
                );
            }
            if ($storeId === $samplesInfo['hyva_store_id']
                && $samplesInfo['hyva_customer_id']
            ) {
                $customerCookieLine = $this->obtainCustomerCookieLine(
                    $customerCookieProvider,
                    $store,
                    (int) $samplesInfo['hyva_customer_id']
                );
            }

            foreach ($requestPaths as $requestPath) {
                $url = $baseUrl . '/' . ltrim($requestPath, '/');
                if ($samplesInfo['guest']) {
                    $targets['guest'][] = $this->buildTargetBlock(
                        $url . '?vegeta_bypass=' . $requestNumber,
                        []
                    );
                    ++$requestNumber;
                }
                if ($samplesInfo['customer_id'] || $samplesInfo['hyva_customer_id']) {
                    $targets['customer'][] = $this->buildTargetBlock(
                        $url . '?vegeta_bypass=' . $requestNumber,
                        null === $customerCookieLine ? [] : [$customerCookieLine]
                    );
                    ++$requestNumber;
                }
            }
        }

        return $targets;
    }

    /**
     * @param string[] $productTypes
     * @param int[] $excludeProductIds
     * @return string[]
     */
    private function fetchProductRequestPaths(
        AutoProductsProvider $autoProductsProvider,
        ProductLinkProductIdsProvider $productLinkProductIdsProvider,
        int $storeId,
        array $productTypes,
        array $excludeProductIds,
        int $limit,
        ?int $seed,
        OutputInterface $output
    ): array {
        $requestPaths = [];
        $output->writeln(sprintf('Getting results from AutoProductsProvider in store ID %d', $storeId));

        foreach ($productTypes as $productType) {
            for ($index = 0; $index < $limit; ++$index) {
                $rows = $autoProductsProvider->provide(
                    $storeId,
                    $productType,
                    1,
                    $seed,
                    $excludeProductIds
                );
                if (!$rows) {
                    $rows = $autoProductsProvider->provide(
                        $storeId,
                        $productType,
                        1,
                        $seed
                    );
                    if (!$rows) {
                        $output->writeln(sprintf(
                            "AutoProductsProvider returned empty result for product type '%s' in store ID %d",
                            $productType,
                            $storeId
                        ));
                        continue;
                    }
                }

                $requestPath = $rows[0]['request_path'];
                if ('' === trim($requestPath)) {
                    $output->writeln(sprintf(
                        "AutoProductsProvider returned empty requestPath for product type '%s' in store ID %d",
                        $productType,
                        $storeId
                    ));
                    continue;
                }
                $output->writeln(sprintf(
                    "AutoProductsProvider returned request path '%s' for product type '%s' in store ID %d",
                    $requestPath,
                    $productType,
                    $storeId
                ));
                $requestPaths[] = $requestPath;

                $productId = $rows[0]['entity_id'];
                $linkedProductIds = $productLinkProductIdsProvider->provide($productId);
                $excludeProductIds = array_values(array_unique(array_merge(
                    $excludeProductIds,
                    [$productId],
                    $linkedProductIds
                )));
            }
        }

        $requestPaths = array_values(array_unique($requestPaths));
        $output->writeln(sprintf(
            'AutoProductsProvider returned %d request paths in store ID %d',
            count($requestPaths),
            $storeId
        ));

        return $requestPaths;
    }

    private function obtainCustomerCookieLine(
        CustomerCookieProvider $customerCookieProvider,
        StoreInterface $store,
        int $customerId
    ): string {
        $previousStoreCode = null;
        if (method_exists($this->storeManager, 'getStore')
            && method_exists($this->storeManager, 'setCurrentStore')
        ) {
            try {
                $previousStoreCode = $this->storeManager->getStore()->getCode();
            } catch (\Throwable $exception) {
                $previousStoreCode = null;
            }
            $this->storeManager->setCurrentStore($store);
        }

        try {
            $cookieHeader = $customerCookieProvider->provide($customerId);
        } finally {
            if (null !== $previousStoreCode) {
                $this->storeManager->setCurrentStore($previousStoreCode);
            }
        }

        if (!is_string($cookieHeader)
            || 0 !== stripos($cookieHeader, 'Cookie:')
        ) {
            throw new RuntimeException(
                'CustomerCookieProvider did not return a Cookie header for customer ID ' . $customerId
            );
        }

        return $cookieHeader;
    }

    /**
     * @param string[] $headerLines
     */
    private function buildTargetBlock(string $url, array $headerLines): string
    {
        $block = 'GET ' . $url . "\n";
        foreach ($headerLines as $headerLine) {
            $block .= $headerLine . "\n";
        }

        return $block;
    }
}
