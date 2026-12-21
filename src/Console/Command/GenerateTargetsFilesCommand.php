<?php

declare(strict_types=1);

namespace Energetic\M2EnergeticBenchmark\Console\Command;

use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\UrlInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Energetic\M2Energetic\Api\CollectMetadataInterface;
use Energetic\M2Energetic\Api\RegistryMetadataInterface;
use Energetic\M2Energetic\Api\UrlRequesterMetadataInterface;
use Energetic\M2Energetic\Model\Registry as EnergeticRegistry;
use Energetic\M2Energetic\Provider\AutoProductsProvider;
use Energetic\M2Energetic\Provider\AutoProductsProviderFactory;
use Energetic\M2Energetic\Provider\CustomerCookieProvider;
use Energetic\M2Energetic\Provider\CustomerCookieProviderFactory;
use Energetic\M2Energetic\Provider\ProductLinkProductIdsProvider;
use Energetic\M2Energetic\Provider\ProductLinkProductIdsProviderFactory;
use Energetic\M2EnergeticCollector\Provider\AutoPathsProvider;
use Energetic\M2EnergeticCollector\Provider\AutoPathsProviderFactory;
use Energetic\M2EnergeticCollector\Provider\HomepageProductIdsProvider;
use Energetic\M2EnergeticCollector\Provider\HomepageProductIdsProviderFactory;
use Energetic\M2EnergeticCollector\Provider\ProductsDataByPathsProvider;
use Energetic\M2EnergeticCollector\Provider\ProductsDataByPathsProviderFactory;
use Energetic\M2EnergeticCollector\Validator\CustomerForStoreValidator;
use Energetic\M2EnergeticCollector\Validator\StoreHasNoProductRatingsValidator;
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
    private const OPTION_USE_SAMPLES = 'use-samples';
    private const OPTION_STORE_ID = 'store-id';
    private const OPTION_HYVA_STORE_ID = 'hyva-store-id';
    private const OPTION_PATH = 'path';
    private const OPTION_CUSTOMER_ID = 'customer-id';
    private const OPTION_HYVA_CUSTOMER_ID = 'hyva-customer-id';
    private const OPTION_EXCLUDE_COLD_VARIATION = 'exclude-cold-variation';
    private const OPTION_EXCLUDE_HOT_VARIATION = 'exclude-hot-variation';
    private const OPTION_EXCLUDE_GUEST_VARIATION = 'exclude-guest-variation';
    private const OPTION_EXCLUDE_CUSTOMER_VARIATION = 'exclude-customer-variation';
    private const OPTION_AUTO = 'auto';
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
     * @var EnergeticRegistry
     */
    private $energeticRegistry;

    /** @var AutoProductsProviderFactory */
    private $autoProductsProviderFactory;

    /** @var ProductLinkProductIdsProviderFactory */
    private $productLinkProductIdsProviderFactory;

    /** @var CustomerCookieProviderFactory */
    private $customerCookieProviderFactory;

    /** @var AutoPathsProviderFactory */
    private $autoPathsProviderFactory;

    /** @var HomepageProductIdsProviderFactory */
    private $homepageProductIdsProviderFactory;

    /** @var ProductsDataByPathsProviderFactory */
    private $productsDataByPathsProviderFactory;

    /** @var CustomerForStoreValidator */
    private $customerForStoreValidator;

    /** @var StoreHasNoProductRatingsValidator */
    private $storeHasNoProductRatingsValidator;

    public function __construct(
        State $appState,
        StoreManagerInterface $storeManager,
        EnergeticRegistry $energeticRegistry,
        AutoProductsProviderFactory $autoProductsProviderFactory,
        ProductLinkProductIdsProviderFactory $productLinkProductIdsProviderFactory,
        CustomerCookieProviderFactory $customerCookieProviderFactory,
        AutoPathsProviderFactory $autoPathsProviderFactory,
        HomepageProductIdsProviderFactory $homepageProductIdsProviderFactory,
        ProductsDataByPathsProviderFactory $productsDataByPathsProviderFactory,
        CustomerForStoreValidator $customerForStoreValidator,
        StoreHasNoProductRatingsValidator $storeHasNoProductRatingsValidator,
        ?string $name = null
    ) {
        parent::__construct($name);
        $this->appState = $appState;
        $this->storeManager = $storeManager;
        $this->energeticRegistry = $energeticRegistry;
        $this->autoProductsProviderFactory = $autoProductsProviderFactory;
        $this->productLinkProductIdsProviderFactory = $productLinkProductIdsProviderFactory;
        $this->customerCookieProviderFactory = $customerCookieProviderFactory;
        $this->autoPathsProviderFactory = $autoPathsProviderFactory;
        $this->homepageProductIdsProviderFactory = $homepageProductIdsProviderFactory;
        $this->productsDataByPathsProviderFactory = $productsDataByPathsProviderFactory;
        $this->customerForStoreValidator = $customerForStoreValidator;
        $this->storeHasNoProductRatingsValidator = $storeHasNoProductRatingsValidator;
    }

    protected function configure(): void
    {
        $this->setName(self::COMMAND_NAME)
            ->setDescription('Generate Vegeta targets from samples or explicit product paths');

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
        $this->addOption(
            self::OPTION_USE_SAMPLES,
            null,
            InputOption::VALUE_NONE,
            'Use previously collected sample metadata and product IDs'
        );
        $this->addOption(
            self::OPTION_STORE_ID,
            null,
            InputOption::VALUE_REQUIRED,
            'Luma store ID'
        );
        $this->addOption(
            self::OPTION_HYVA_STORE_ID,
            null,
            InputOption::VALUE_REQUIRED,
            'Optional Hyva store ID'
        );
        $this->addOption(
            self::OPTION_PATH,
            null,
            InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
            'Product request path; may be specified multiple times'
        );
        $this->addOption(
            self::OPTION_CUSTOMER_ID,
            null,
            InputOption::VALUE_REQUIRED,
            'Customer ID for the Luma store customer variation'
        );
        $this->addOption(
            self::OPTION_HYVA_CUSTOMER_ID,
            null,
            InputOption::VALUE_REQUIRED,
            'Customer ID for the Hyva store customer variation'
        );
        $this->addOption(
            self::OPTION_EXCLUDE_COLD_VARIATION,
            null,
            InputOption::VALUE_NONE,
            'Exclude cold benchmark requests'
        );
        $this->addOption(
            self::OPTION_EXCLUDE_HOT_VARIATION,
            null,
            InputOption::VALUE_NONE,
            'Exclude hot benchmark requests'
        );
        $this->addOption(
            self::OPTION_EXCLUDE_GUEST_VARIATION,
            null,
            InputOption::VALUE_NONE,
            'Exclude guest targets'
        );
        $this->addOption(
            self::OPTION_EXCLUDE_CUSTOMER_VARIATION,
            null,
            InputOption::VALUE_NONE,
            'Exclude customer targets'
        );
        $this->addOption(
            self::OPTION_AUTO,
            null,
            InputOption::VALUE_NONE,
            'Automatically select products for supported product types'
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
            $useSamples = (bool) $input->getOption(self::OPTION_USE_SAMPLES);
            $generationOptions = null;
            if ($useSamples) {
                $samplesInfo = $this->readSamplesInfo($fullActionName);
                $this->validateSamplesInfo($samplesInfo);
            } else {
                $generationOptions = $this->readGenerationOptions($input);
                $samplesInfo = $generationOptions;
            }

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
            $autoProductsProvider = $this->autoProductsProviderFactory->create();
            /** @var ProductLinkProductIdsProvider $productLinkProductIdsProvider */
            $productLinkProductIdsProvider = $this->productLinkProductIdsProviderFactory->create();
            /** @var CustomerCookieProvider $customerCookieProvider */
            $customerCookieProvider = $this->customerCookieProviderFactory->create();

            if (!$useSamples) {
                if (!$this->validateGenerationStores($generationOptions, $output)) {
                    return 1;
                }

                if (!$generationOptions['auto']) {
                    /** @var ProductsDataByPathsProvider $productsDataByPathsProvider */
                    $productsDataByPathsProvider = $this->productsDataByPathsProviderFactory->create();
                    /** @var HomepageProductIdsProvider $homepageProductIdsProvider */
                    $homepageProductIdsProvider = $this->homepageProductIdsProviderFactory->create();
                    $samplesInfo['request_paths_by_store'] = $this->getManualRequestPaths(
                        $productsDataByPathsProvider,
                        $homepageProductIdsProvider,
                        $generationOptions['paths'],
                        [$generationOptions['store_id'], $generationOptions['hyva_store_id']],
                        $maxUrls,
                        $output
                    );
                } else {
                    /** @var AutoPathsProvider $autoPathsProvider */
                    $autoPathsProvider = $this->autoPathsProviderFactory->create();
                    /** @var HomepageProductIdsProvider $homepageProductIdsProvider */
                    $homepageProductIdsProvider = $this->homepageProductIdsProviderFactory->create();
                    $samplesInfo['request_paths_by_store'] = [];
                    $samplesInfo['product_types'] = [];
                    foreach ([$generationOptions['store_id'], $generationOptions['hyva_store_id']] as $storeId) {
                        if (null === $storeId) {
                            continue;
                        }

                        $this->storeHasNoProductRatingsValidator->execute($storeId, $output);
                        [$selectedPaths, $selectedTypes, $excludedProductIds] = $autoPathsProvider->provide(
                            $storeId,
                            null,
                            $seed,
                            $output
                        );
                        if ([] === $selectedPaths) {
                            throw new RuntimeException('No auto product paths found for store ID ' . $storeId . '.');
                        }

                        $homepageProductIds = array_map(
                            'intval',
                            $homepageProductIdsProvider->provide($storeId)
                        );
                        $selectedProductIds = array_map('intval', $excludedProductIds);
                        $selectedLinkProductIds = [];
                        foreach ($selectedProductIds as $selectedProductId) {
                            $selectedLinkProductIds = array_merge(
                                $selectedLinkProductIds,
                                $productLinkProductIdsProvider->provide($selectedProductId)
                            );
                        }

                        $excludeProductIds = array_values(array_unique(array_merge(
                            $homepageProductIds,
                            array_map('intval', $selectedLinkProductIds)
                        )));
                        $excludeLinkProductIds = array_values(array_unique(array_merge(
                            $homepageProductIds,
                            $selectedProductIds
                        )));
                        $requestPaths = $selectedPaths;
                        if ($maxUrls > 1) {
                            $requestPaths = array_merge(
                                $requestPaths,
                                $this->fetchProductRequestPaths(
                                    $autoProductsProvider,
                                    $productLinkProductIdsProvider,
                                    $storeId,
                                    $selectedTypes,
                                    $excludeProductIds,
                                    $maxUrls - 1,
                                    $seed,
                                    $output,
                                    $excludeLinkProductIds,
                                    false,
                                    true
                                )
                            );
                        }
                        $samplesInfo['request_paths_by_store'][$storeId] = array_values(array_unique($requestPaths));
                        $samplesInfo['product_types'] = array_values(array_unique(array_merge(
                            $samplesInfo['product_types'],
                            $selectedTypes
                        )));
                    }
                }
            }

            $targetGroups = $this->generateTargets(
                $autoProductsProvider,
                $productLinkProductIdsProvider,
                $customerCookieProvider,
                $samplesInfo,
                $maxUrls,
                $seed,
                $output
            );
            $targetsDirectory = BP . '/var/energetic/benchmark';
            if (!is_dir($targetsDirectory)
                && !mkdir($targetsDirectory, 0755, true)
                && !is_dir($targetsDirectory)
            ) {
                throw new RuntimeException('Failed to create directory: ' . $targetsDirectory);
            }

            if (!$useSamples) {
                $metadataPath = $targetsDirectory . '/metadata.txt';
                if (is_file($metadataPath)
                    && !unlink($metadataPath)
                ) {
                    throw new RuntimeException('Failed to remove stale benchmark metadata: ' . $metadataPath);
                }
            }

            if (!$useSamples
                && [] === $targetGroups['guest']
                && [] === $targetGroups['customer']
            ) {
                foreach (['guest', 'customer'] as $group) {
                    $staleTargetsFile = $targetsDirectory . '/targets_' . $group . '.txt';
                    if (is_file($staleTargetsFile)) {
                        unlink($staleTargetsFile);
                    }
                }

                throw new RuntimeException('No product URLs found.');
            }

            foreach (['guest', 'customer'] as $group) {
                if ([] === $targetGroups[$group]) {
                    continue;
                }

                $targetsFile = $targetsDirectory . '/targets_' . $group . '.txt';
                if (false === file_put_contents($targetsFile, implode("\n\n", $targetGroups[$group]))) {
                    throw new RuntimeException('Failed to write targets file: ' . $targetsFile);
                }
                $output->writeln(sprintf(
                    'Wrote %d targets to %s',
                    count($targetGroups[$group]),
                    $targetsFile
                ));
            }

            if (!$useSamples) {
                foreach (['guest', 'customer'] as $group) {
                    if ([] !== $targetGroups[$group]) {
                        continue;
                    }

                    $staleTargetsFile = $targetsDirectory . '/targets_' . $group . '.txt';
                    if (is_file($staleTargetsFile)) {
                        unlink($staleTargetsFile);
                    }
                }
            }

            if (!$useSamples) {
                $this->writeBenchmarkMetadata($targetsDirectory, $samplesInfo);
            } else {
                if ([] === $targetGroups['guest'] && [] === $targetGroups['customer']) {
                    throw new RuntimeException('No product URLs found.');
                }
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

    private function readGenerationOptions(InputInterface $input): array
    {
        $options = [
            'store_id' => $this->parsePositiveIntegerOption(
                $input->getOption(self::OPTION_STORE_ID),
                self::OPTION_STORE_ID
            ),
            'hyva_store_id' => $this->parsePositiveIntegerOption(
                $input->getOption(self::OPTION_HYVA_STORE_ID),
                self::OPTION_HYVA_STORE_ID
            ),
            'paths' => array_values(array_unique(array_filter(array_map(
                'trim',
                (array) $input->getOption(self::OPTION_PATH)
            ), 'strlen'))),
            'customer_id' => $this->parsePositiveIntegerOption(
                $input->getOption(self::OPTION_CUSTOMER_ID),
                self::OPTION_CUSTOMER_ID
            ),
            'hyva_customer_id' => $this->parsePositiveIntegerOption(
                $input->getOption(self::OPTION_HYVA_CUSTOMER_ID),
                self::OPTION_HYVA_CUSTOMER_ID
            ),
            'exclude_cold' => (bool) $input->getOption(self::OPTION_EXCLUDE_COLD_VARIATION),
            'exclude_hot' => (bool) $input->getOption(self::OPTION_EXCLUDE_HOT_VARIATION),
            'exclude_guest' => (bool) $input->getOption(self::OPTION_EXCLUDE_GUEST_VARIATION),
            'exclude_customer' => (bool) $input->getOption(self::OPTION_EXCLUDE_CUSTOMER_VARIATION),
            'auto' => (bool) $input->getOption(self::OPTION_AUTO),
        ];

        if (!$options['auto']
            && !$options['paths']
        ) {
            throw new \InvalidArgumentException('At least one --path is required when --auto is not used.');
        }

        if ($options['exclude_cold']
            && $options['exclude_hot']
        ) {
            throw new \InvalidArgumentException('At least one cold or hot variation must remain enabled.');
        }
        if ($options['exclude_guest']
            && null === $options['customer_id']
            && null === $options['hyva_customer_id']
        ) {
            throw new \InvalidArgumentException(
                'Guest variation cannot be excluded without specifying --customer-id or --hyva-customer-id.'
            );
        }

        if (null === $options['store_id']
            && null === $options['hyva_store_id']
        ) {
            throw new \InvalidArgumentException('Either --store-id or --hyva-store-id must be specified.');
        }
        if (null !== $options['store_id']
            && $options['store_id'] === $options['hyva_store_id']
        ) {
            throw new \InvalidArgumentException('--store-id and --hyva-store-id cannot be equal.');
        }
        if (null === $options['store_id']
            && null !== $options['customer_id']
        ) {
            throw new \InvalidArgumentException('--customer-id requires --store-id.');
        }
        if (null === $options['hyva_store_id']
            && null !== $options['hyva_customer_id']
        ) {
            throw new \InvalidArgumentException('--hyva-customer-id requires --hyva-store-id.');
        }

        $hasCustomerForSelectedStores = !$options['exclude_customer']
            && ((null !== $options['store_id'] && null !== $options['customer_id'])
                || (null !== $options['hyva_store_id'] && null !== $options['hyva_customer_id']));

        return [
            'product_types' => $options['auto'] ? CollectMetadataInterface::SUPPORTED_PRODUCT_TYPES : [],
            'product_ids' => [],
            'store_id' => $options['store_id'],
            'hyva_store_id' => $options['hyva_store_id'],
            'customer' => $hasCustomerForSelectedStores,
            'customer_id' => $options['customer_id'],
            'hyva_customer_id' => $options['hyva_customer_id'],
            'guest' => !$options['exclude_guest'],
            'cold_requests' => !$options['exclude_cold'],
            'hot_requests' => !$options['exclude_hot'],
            'auto' => $options['auto'],
            'paths' => $options['paths'],
            'customer_variation' => $hasCustomerForSelectedStores,
        ];
    }

    private function parsePositiveIntegerOption($value, string $optionName): ?int
    {
        if (null === $value || '' === (string) $value) {
            return null;
        }

        $value = (string) $value;
        if (!ctype_digit($value)
            || (int) $value <= 0
        ) {
            throw new \InvalidArgumentException('--' . $optionName . ' must be a positive integer.');
        }

        return (int) $value;
    }

    private function validateGenerationStores(array $options, OutputInterface $output): bool
    {
        $stores = [
            [
                'id' => $options['store_id'],
                'customer_id' => $options['customer_id'],
                'store_option' => '--store-id',
                'customer_option' => '--customer-id',
            ],
            [
                'id' => $options['hyva_store_id'],
                'customer_id' => $options['hyva_customer_id'],
                'store_option' => '--hyva-store-id',
                'customer_option' => '--hyva-customer-id',
            ],
        ];

        foreach ($stores as $storeOptions) {
            if (null === $storeOptions['id']) {
                continue;
            }

            try {
                $store = $this->storeManager->getStore($storeOptions['id']);
            } catch (\Throwable $exception) {
                throw new RuntimeException('Store does not exist: ' . $storeOptions['id'], 0, $exception);
            }
            if ((int) $store->getId() !== $storeOptions['id']
                || (method_exists($store, 'isActive') && !$store->isActive())
            ) {
                throw new RuntimeException('Store is missing or inactive: ' . $storeOptions['id']);
            }


            if (null !== $storeOptions['customer_id']
                && !$this->customerForStoreValidator->execute(
                    $storeOptions['customer_id'],
                    $storeOptions['id'],
                    $storeOptions['customer_option'],
                    $output
                )
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param string[] $paths
     * @param int[] $storeIds
     * @return array<int, string[]>
     */
    private function getManualRequestPaths(
        ProductsDataByPathsProvider $productsDataByPathsProvider,
        HomepageProductIdsProvider $homepageProductIdsProvider,
        array $paths,
        array $storeIds,
        int $maxUrlsPerProductType,
        OutputInterface $output
    ): array {
        $requestPathsByStore = [];
        foreach ($storeIds as $storeId) {
            if (null === $storeId) {
                continue;
            }

            $homepageProductIds = array_map('intval', $homepageProductIdsProvider->provide($storeId));
            $pathsByProductType = [];
            foreach ($paths as $path) {
                $productTypes = $productsDataByPathsProvider->provide(
                    $storeId,
                    [$path],
                    ProductsDataByPathsProvider::DATA_KEY_TYPE_ID
                );
                if (1 !== count($productTypes)) {
                    throw new RuntimeException(
                        'Could not detect exactly one supported product type for path "'
                        . $path . '" in store ID ' . $storeId . '.'
                    );
                }

                $productIds = array_map('intval', $productsDataByPathsProvider->provide(
                    $storeId,
                    [$path],
                    ProductsDataByPathsProvider::DATA_KEY_ENTITY_ID
                ));
                if (array_intersect($productIds, $homepageProductIds)) {
                    throw new RuntimeException(
                        'Product path "' . $path . '" resolves to a product on the store homepage.'
                    );
                }


                $productType = reset($productTypes);
                $resolvedPaths = $productsDataByPathsProvider->provide(
                    $storeId,
                    [$path],
                    ProductsDataByPathsProvider::DATA_KEY_REQUEST_PATH
                );
                if ([] === $resolvedPaths) {
                    throw new RuntimeException(
                        'Could not resolve product request path "' . $path . '" in store ID ' . $storeId . '.'
                    );
                }

                $remaining = $maxUrlsPerProductType - count($pathsByProductType[$productType] ?? []);
                if ($remaining > 0) {
                    $pathsByProductType[$productType] = array_merge(
                        $pathsByProductType[$productType] ?? [],
                        array_slice($resolvedPaths, 0, $remaining)
                    );
                }
            }

            $requestPaths = [];
            foreach ($pathsByProductType as $productTypePaths) {
                $requestPaths = array_merge($requestPaths, $productTypePaths);
            }
            $requestPathsByStore[$storeId] = array_values(array_unique($requestPaths));
            $output->writeln(sprintf(
                'Resolved %d product request paths in store ID %d',
                count($requestPathsByStore[$storeId]),
                $storeId
            ));
        }

        return $requestPathsByStore;
    }

    private function writeBenchmarkMetadata(string $targetsDirectory, array $metadata): void
    {
        $contents = sprintf(
            "guest: %s\ncustomer: %s\ncold_requests: %s\nhot_requests: %s\n",
            $metadata['guest'] ? 'yes' : 'no',
            $metadata['customer'] ? 'yes' : 'no',
            $metadata['cold_requests'] ? 'yes' : 'no',
            $metadata['hot_requests'] ? 'yes' : 'no'
        );
        $metadataPath = $targetsDirectory . '/metadata.txt';
        if (false === file_put_contents($metadataPath, $contents)) {
            throw new RuntimeException('Failed to write benchmark metadata: ' . $metadataPath);
        }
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
     *     hot_requests: bool,
     *     auto?: bool,
     *     paths?: string[],
     *     customer_variation?: bool,
     *     request_paths_by_store?: array<int, string[]>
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

            $requestPaths = isset($samplesInfo['request_paths_by_store'][$storeId])
                ? $samplesInfo['request_paths_by_store'][$storeId]
                : $this->fetchProductRequestPaths(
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

            $customerId = null;
            if ($storeId === $samplesInfo['store_id']) {
                $customerId = $samplesInfo['customer_id'];
            } elseif ($storeId === $samplesInfo['hyva_store_id']) {
                $customerId = $samplesInfo['hyva_customer_id'];
            }
            if (isset($samplesInfo['customer_variation'])
                && !$samplesInfo['customer_variation']
            ) {
                $customerId = null;
            }

            $customerCookieLine = null;
            if (null !== $customerId) {
                $customerCookieLine = $this->obtainCustomerCookieLine(
                    $customerCookieProvider,
                    $store,
                    (int) $customerId
                );
            }

            foreach ($requestPaths as $requestPath) {
                $url = $baseUrl . '/' . ltrim($requestPath, '/');
                $separator = false === strpos($url, '?') ? '?' : '&';
                if ($samplesInfo['guest']) {
                    $targets['guest'][] = $this->buildTargetBlock(
                        $url . $separator . 'vegeta_bypass=' . $requestNumber,
                        []
                    );
                    ++$requestNumber;
                }
                $hasCustomerVariation = isset($samplesInfo['customer_variation'])
                    ? $samplesInfo['customer_variation'] && null !== $customerId
                    : ($samplesInfo['customer_id'] || $samplesInfo['hyva_customer_id']);
                if ($hasCustomerVariation) {
                    $targets['customer'][] = $this->buildTargetBlock(
                        $url . $separator . 'vegeta_bypass=' . $requestNumber,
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
        OutputInterface $output,
        array $excludeLinkProductIds = [],
        bool $retryWithoutExclusions = true,
        bool $collectStyleExclusions = false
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
                    $excludeProductIds,
                    $excludeLinkProductIds
                );
                if (!$rows && $retryWithoutExclusions) {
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
                if (!$rows) {
                    $output->writeln(sprintf(
                        "AutoProductsProvider returned empty result for product type '%s' in store ID %d",
                        $productType,
                        $storeId
                    ));
                    continue;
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
                if ($collectStyleExclusions) {
                    $excludeProductIds = array_values(array_unique(array_merge(
                        $excludeProductIds,
                        $linkedProductIds
                    )));
                    $excludeLinkProductIds = array_values(array_unique(array_merge(
                        $excludeLinkProductIds,
                        [$productId]
                    )));
                } else {
                    $excludeProductIds = array_values(array_unique(array_merge(
                        $excludeProductIds,
                        [$productId],
                        $linkedProductIds
                    )));
                }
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
