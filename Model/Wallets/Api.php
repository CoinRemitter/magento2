<?php

namespace Coinremitter\Checkout\Model\Wallets;

use Magento\Framework\HTTP\ZendClientFactory;
use Magento\Framework\Encryption\EncryptorInterface;
use Laminas\Http\Client;
use Laminas\Http\Request;
use Magento\Framework\App\ProductMetadataInterface;

class Api
{
    protected $_httpClient;
    protected $api_url;
    protected $_debug_logger;
    protected $encryptor;
    protected $pluginVersion;
    private $apiVersion = 'v1';
    protected $storeManager;
    private $currencyFactory;
    protected $magentoVersion;
    private $url = 'https://api.coinremitter.com/';
    public $orderStatusCode = [
        'pending' => 0,
        'paid' => 1,
        'under_paid' => 2,
        'over_paid' => 3,
        'expired' => 4,
        'cancelled' => 5,
    ];

    public $orderStatus = ['Pending', 'Paid', 'Under Paid', 'Over Paid', 'Expired', 'Cancelled'];
    public $truncationValue = 0.05; // in USD

    public function __construct(
        ZendClientFactory $httpClient,
        \Psr\Log\LoggerInterface $debug_logger,
        EncryptorInterface $encryptor,
        ProductMetadataInterface $productMetadata,
        \Magento\Directory\Model\CurrencyFactory $currencyFactory,
        \Magento\Store\Model\StoreManagerInterface $storeManagerObj,
    ) {
        $this->_httpClient = new Client();
        $object = \Magento\Framework\App\ObjectManager::getInstance();
        $this->pluginVersion = $object->get('Magento\Framework\Module\ModuleList')->getOne('Coinremitter_Checkout')['setup_version'];
        $this->api_url = $this->url . $this->apiVersion;
        $this->_debug_logger = $debug_logger;
        $this->encryptor = $encryptor;
        $this->currencyFactory = $currencyFactory;
        $this->storeManager = $storeManagerObj;
        $this->magentoVersion = $productMetadata->getVersion();
    }

    public function getWalletBalance($param = [], $header = [])
    {
        if (!isset($header['x-api-key']) || !isset($header['x-api-password'])) {
            return ['success' => 0, 'msg' => 'API key and password is required'];
        }
        $header = [
            'x-api-key:' . $header['x-api-key'],
            'x-api-password:' . $this->encryptor->decrypt($header['x-api-password'])
        ];
        return $this->apiCaller("/wallet/balance", $param, $header);
    }
    public function getNewAddress($param = [], $header = [])
    {
        if (!isset($header['x-api-key']) || !isset($header['x-api-password'])) {
            return ['success' => 0, 'msg' => 'API key and password is required'];
        }
        $header = [
            'x-api-key:' . $header['x-api-key'],
            'x-api-password:' . $this->encryptor->decrypt($header['x-api-password'])
        ];
        return $this->apiCaller("/wallet/address/create", $param, $header);
    }
    public function getTransactionByAddress($param = [], $header = [])
    {
        if (!isset($header['x-api-key']) || !isset($header['x-api-password'])) {
            return ['success' => 0, 'msg' => 'API key and password is required'];
        }
        $header = [
            'x-api-key:' . $header['x-api-key'],
            'x-api-password:' . $this->encryptor->decrypt($header['x-api-password'])
        ];
        return $this->apiCaller("/wallet/address/transactions", $param, $header);
    }
    public function getTransaction($param = [], $header = [])
    {
        if (!isset($header['x-api-key']) || !isset($header['x-api-password'])) {
            return ['success' => 0, 'msg' => 'API key and password is required'];
        }
        $header = [
            'x-api-key:' . $header['x-api-key'],
            'x-api-password:' . $this->encryptor->decrypt($header['x-api-password'])
        ];
        return $this->apiCaller("/wallet/transaction", $param, $header);
    }
    public function checkTransactionExists($transactions, $trx_id)
    {
        foreach ($transactions as $transaction) {
            if ($transaction['txid'] == $trx_id) {
                return $transaction;
            }
        }
        return [];
    }

    public function getCoinData($coin_symbol)
    {
        $apiResponse = $this->apiCaller("/rate/supported-currency");
        if (!$apiResponse['success']) {
            return [];
        }
        foreach ($apiResponse['data'] as $coin) {
            if ($coin['coin_symbol'] == $coin_symbol) {
                return $coin;
            }
        }
        return [];
    }

    public function getFiatToCryptoRate($param)
    {
        return $this->apiCaller("/rate/fiat-to-crypto", $param);
    }
    public function getCryptoToFiatRate($param)
    {
        return $this->apiCaller("/rate/crypto-to-fiat", $param);
    }

    public function prepareReturnTrxData($transactions)
    {
        foreach ($transactions as $trxId => $trx) {
            unset($transactions[$trxId]['wallet_id']);
            unset($transactions[$trxId]['wallet_name']);
            unset($transactions[$trxId]['type']);
            unset($transactions[$trxId]['label']);
            unset($transactions[$trxId]['required_confirmations']);
            unset($transactions[$trxId]['id']);
        }
        return $transactions;
    }

    public function convertPrice($price, $currencyCodeFrom, $currencyCodeTo)
    {
        $rate = $this->currencyFactory->create()->load($currencyCodeFrom)->convert($price, $currencyCodeTo);
        $convertedPrice = $price * $rate;
        return $convertedPrice;
    }

    private function apiCaller($route, $param = [], $header = null)
    {
        $url = $this->api_url . $route;
        $this->_debug_logger->debug('Called API : ' . $url);
        $userAgent = 'Magento@' . $this->magentoVersion . ', crplugin@' . $this->pluginVersion;
        $apiCaller = new Request();
        $apiCaller->setUri($url);
        $apiCaller->setMethod(Request::METHOD_POST);
        if ($param && !empty($param)) {
            $apiCaller->getPost()->fromArray($param);
        }
        try {
            $requestHeader = [
                'User-Agent:' . $userAgent
            ];
            $this->_httpClient->setRequest($apiCaller);
            if (isset($header['x-api-password'])) {
                $header['x-api-password'] = $this->encryptor->decrypt($header['x-api-password']);
            }
            if ($header) {
                array_push($requestHeader, ...$header);
            }
            $this->_httpClient->setHeaders($requestHeader);
            $res = $this->_httpClient->send();

            $statusCode = $res->getStatusCode();
            $this->_debug_logger->debug("URL : " . $route . " :: Status Code : " . $statusCode);

            $apiRes = json_decode($res->getBody(), true);
            $this->_debug_logger->debug('Api Response : ' . json_encode($apiRes));

            if ($statusCode == 200) {
                if ($apiRes['success'] != 1) {
                    $apiRes = ['success' => 0, 'msg' => 'Oops, something went wrong. Please contact admin.'];
                }
            } else {
                $apiRes = ['success' => 0, 'msg' => 'Oops, something went wrong. Please contact admin.'];
            }
        } catch (\Exception $e) {
            $this->_debug_logger->error($e);
            $this->_debug_logger->error('api caller : error while api call, in catch now');
            $apiRes = ['success' => 0, 'msg' => "Couldn't connect to coinremitter.com. Please check your internet connection"];
        }
        return $apiRes;
    }
    public function getApiUrl()
    {
        return $this->api_url;
    }

    /**
     * Check whether the Magento order is in a canceled or closed state/status.
     *
     * @param \Magento\Sales\Api\Data\OrderInterface|\Magento\Sales\Model\Order $order
     * @return bool
     */
    public function isMagentoOrderClosedOrCanceled($order): bool
    {
        if (!$order || !$order->getId()) {
            return true;
        }
        $orderState = $order->getState();
        $orderStatus = strtolower((string)$order->getStatus());
        return $order->isCanceled()
            || in_array(
                $orderState,
                [\Magento\Sales\Model\Order::STATE_CANCELED, \Magento\Sales\Model\Order::STATE_CLOSED],
                true
            )
            || in_array($orderStatus, ['canceled', 'closed'], true);
    }

    /**
     * Check whether payment processing must stop because the order was cancelled or closed.
     * Expired invoices remain handled by the expired-invoice flow.
     *
     * @param \Magento\Sales\Api\Data\OrderInterface|\Magento\Sales\Model\Order $order
     * @param int|string $coinremitterOrderStatus
     * @return bool
     */
    public function isOrderCancelledOrClosed($order, $coinremitterOrderStatus): bool
    {
        if ($coinremitterOrderStatus == $this->orderStatusCode['cancelled']) {
            return true;
        }
        return $this->isMagentoOrderClosedOrCanceled($order)
            && $coinremitterOrderStatus != $this->orderStatusCode['expired'];
    }

    /**
     * Transition a Magento order to the configured paid status and unlock downloadable links.
     *
     * @param int|string $orderId
     * @return void
     */
    public function confirmOrder($orderId): void
    {
        $objectManager = \Magento\Framework\App\ObjectManager::getInstance();
        $orders = $objectManager->create('\Magento\Sales\Model\Order')->load($orderId);
        if (!$orders->getId() || $this->isMagentoOrderClosedOrCanceled($orders)) {
            return;
        }
        $scopeConfig = $objectManager->get(\Magento\Framework\App\Config\ScopeConfigInterface::class);
        $orderState = $scopeConfig->getValue(
            'payment/coinremitter_checkout/order_status',
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE
        );
        if ($orderState) {
            $orders->setStatus($orderState);
            $orders->save();
        }
        $productRepository = $objectManager->get(\Magento\Catalog\Api\ProductRepositoryInterface::class);
        $isDownloadableType = false;
        foreach ($orders->getAllItems() as $item) {
            $product = $productRepository->get($item->getSku());
            if ($product->getTypeId() === \Magento\Downloadable\Model\Product\Type::TYPE_DOWNLOADABLE) {
                $isDownloadableType = true;
                break;
            }
        }
        if ($isDownloadableType) {
            $resource = $objectManager->get(\Magento\Framework\App\ResourceConnection::class);
            $connection = $resource->getConnection();
            $status = \Magento\Downloadable\Model\Link\Purchased\Item::LINK_STATUS_AVAILABLE;
            $sql = "UPDATE downloadable_link_purchased_item SET status = ? WHERE purchased_id IN (SELECT purchased_id FROM downloadable_link_purchased WHERE order_id = ?)";
            $connection->query($sql, [$status, $orderId]);
        }
    }

    /**
     * Whether a coinremitter_orders status can still transition to expired.
     *
     * @param int|string $coinremitterOrderStatus
     * @return bool
     */
    public function isInvoiceExpirable($coinremitterOrderStatus): bool
    {
        return in_array(
            (int)$coinremitterOrderStatus,
            [$this->orderStatusCode['pending'], $this->orderStatusCode['under_paid']],
            true
        );
    }

    /**
     * Parse a CoinRemitter transaction timestamp in UTC seconds.
     *
     * @param array $trx
     * @return int
     */
    public function getTransactionTimestamp(array $trx): int
    {
        if (!empty($trx['date'])) {
            $ts = strtotime((string)$trx['date']);
            if ($ts !== false) {
                return $ts;
            }
        }
        if (!empty($trx['transaction_timestamp'])) {
            return (int)floor(((float)$trx['transaction_timestamp']) / 1000);
        }
        return 0;
    }

    /**
     * Determine whether a transaction occurred at or before the invoice expiry timestamp.
     *
     * @param array $trx
     * @param int $expireTimestamp
     * @return bool
     */
    public function isTransactionPreExpiry(array $trx, int $expireTimestamp): bool
    {
        if ($expireTimestamp <= 0) {
            return true;
        }
        $txTimestamp = $this->getTransactionTimestamp($trx);
        return $txTimestamp > 0 && $txTimestamp <= $expireTimestamp;
    }

    /**
     * Determine whether any receive transaction created at or before expiry is still unconfirmed.
     *
     * @param array $transactions
     * @param int $expireTimestamp
     * @return bool
     */
    public function hasUnconfirmedPreExpiryTransaction(array $transactions, int $expireTimestamp): bool
    {
        foreach ($transactions as $trx) {
            if (!is_array($trx) || !isset($trx['type']) || $trx['type'] !== 'receive') {
                continue;
            }
            if (!$this->isTransactionPreExpiry($trx, $expireTimestamp)) {
                continue;
            }
            if (isset($trx['status_code']) && (int)$trx['status_code'] === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Aggregate receive transactions for an invoice and compute updated payment status.
     * When the invoice is pending or under_paid and has an expiry timestamp, post-expiry
     * transactions are excluded so late top-ups cannot settle an expired invoice.
     *
     * @param array $orderData
     * @param array $allTrx
     * @param int $expireTimestamp
     * @return array
     */
    public function syncAddressTransactions(array $orderData, array $allTrx, int $expireTimestamp): array
    {
        $existingMeta = $orderData['transaction_meta'] ?? [];
        if (is_string($existingMeta)) {
            $existingMeta = $existingMeta ? json_decode($existingMeta, true) : [];
        }
        if (!is_array($existingMeta)) {
            $existingMeta = [];
        }

        $enforcePreExpiry = $expireTimestamp > 0 && $this->isInvoiceExpirable($orderData['order_status']);
        $trxMeta = $existingMeta;
        $updateOrderRequired = false;
        $totalPaid = 0;

        foreach ($allTrx as $trx) {
            if (!is_array($trx) || !isset($trx['type']) || $trx['type'] != 'receive') {
                continue;
            }
            if ($enforcePreExpiry && !$this->isTransactionPreExpiry($trx, $expireTimestamp)) {
                continue;
            }

            $transactionInfo = $this->checkTransactionExists($existingMeta, $trx['txid']);
            if (empty($transactionInfo)) {
                $updateOrderRequired = true;
                $trxMeta[$trx['txid']] = $trx;
            } elseif ($transactionInfo['status_code'] != $trx['status_code']) {
                $trxMeta[$trx['txid']] = $trx;
                $updateOrderRequired = true;
            }
            if (isset($trx['status_code']) && (int)$trx['status_code'] === 1) {
                $totalPaid += $trx['amount'];
            }
        }

        $status = (int)$orderData['order_status'];
        $totalFiatPaid = (float)($orderData['paid_fiat_amount'] ?? 0);

        if ($updateOrderRequired) {
            $truncationValue = $this->truncationValue;
            if ($orderData['fiat_symbol'] != 'USD') {
                $conversionParam = [
                    'crypto' => $orderData['coin_symbol'],
                    'crypto_amount' => $orderData['crypto_amount'],
                    'fiat' => 'USD',
                ];
                $cryptoToUsdRate = $this->getCryptoToFiatRate($conversionParam);
                if (!empty($cryptoToUsdRate['success']) && !empty($cryptoToUsdRate['data'][0]['amount'])) {
                    $usdAmount = $cryptoToUsdRate['data'][0]['amount'];
                    if ($usdAmount > 0) {
                        $truncationValue = ($orderData['fiat_amount'] * $truncationValue) / $usdAmount;
                    }
                }
            }
            $truncationValue = number_format($truncationValue, 4, '.', '');
            $totalFiatPaid = number_format(($totalPaid * $orderData['fiat_amount']) / $orderData['crypto_amount'], 2, '.', '');
            $totalFiatPaidWithTruncation = $totalFiatPaid + $truncationValue;

            if ($totalPaid == $orderData['crypto_amount']) {
                $status = $this->orderStatusCode['paid'];
            } elseif ($totalPaid > $orderData['crypto_amount']) {
                $status = $this->orderStatusCode['over_paid'];
            } elseif ($totalPaid != 0 && $totalPaid < $orderData['crypto_amount']) {
                $status = $this->orderStatusCode['under_paid'];
                if ($totalFiatPaidWithTruncation >= $orderData['fiat_amount']) {
                    $status = $this->orderStatusCode['paid'];
                }
            }
        } else {
            $totalPaid = $orderData['paid_crypto_amount'];
        }

        if ((int)$orderData['order_status'] === $this->orderStatusCode['expired']) {
            $status = $this->orderStatusCode['expired'];
        }

        return [
            'update_required' => $updateOrderRequired,
            'trx_meta' => $trxMeta,
            'total_paid' => $totalPaid,
            'total_fiat_paid' => $totalFiatPaid,
            'status' => $status,
        ];
    }
}
