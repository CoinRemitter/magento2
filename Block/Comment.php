<?php

namespace Coinremitter\Checkout\Block;

use Zend\Http\Request;

class Comment extends \Magento\Framework\View\Element\Template
{

    protected $coinremitterPaymentModel;
    protected $apiCall;
    protected $scopeConfig;
    protected $checkoutSession;
    protected $orderManagement;

    public function __construct(
        \Magento\Framework\View\Element\Template\Context $context,
        \Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig,
        \Magento\Framework\Registry $registry,
        \Coinremitter\Checkout\Model\Wallets\Api $apiCall,
        \Coinremitter\Checkout\Model\ResourceModel\CoinremitterPayment\CollectionFactory $coinremitterPaymentModel,
        \Magento\Catalog\Api\ProductRepositoryInterface $productRepository,
        \Magento\Sales\Api\OrderManagementInterface $orderManagement,
        \Magento\Checkout\Model\Session $checkoutSession,
        array $data = []
    ) {
        $this->_coreRegistry = $registry;
        parent::__construct($context, $data);
        $this->apiCall = $apiCall;
        $this->scopeConfig = $scopeConfig;
        $this->checkoutSession = $checkoutSession;
        $this->orderManagement = $orderManagement;
        $this->coinremitterPaymentModel = $coinremitterPaymentModel;
        $this->productRepository = $productRepository;
    }

    public function getOrder()
    {
        return $this->_coreRegistry->registry('current_order');
    }
    public function getOrderId()
    {
        return $this->getOrder()->getEntityId();
    }
    public function getInvoice()
    {
        $orderId = $this->getOrderId();
        $collection = $this->coinremitterPaymentModel->create();
        $collection->addFieldToFilter('order_id', $orderId);
      
        return $collection->getFirstItem();
    }
   
    public function getDetail()
    {
        $order = $this->getorder();
        $orderId = $this->getOrderId();
        $objectManager = \Magento\Framework\App\ObjectManager::getInstance();
        $resource = $objectManager->get('Magento\Framework\App\ResourceConnection');
        $connection = $resource->getConnection();

        $sql = "SELECT * FROM `coinremitter_orders` WHERE order_id = ?";
        $coinremitterOrder = $connection->fetchAll($sql, [$orderId]);
        if (empty($coinremitterOrder)) {
            return [];
        }

        $coinremitterOrder = $coinremitterOrder[0];
        $coin = $coinremitterOrder['coin_symbol'];
        $address = $coinremitterOrder['payment_address'];
        $expire_on = $coinremitterOrder['expiry_date'];
        $order_status = $order->getStatus();

        $statusCode = $this->apiCall->orderStatusCode;
        $orderStatus = $this->apiCall->orderStatus;

        $resultData = [
         'order_id' => $orderId,
         'baseurl' => $this->getBaseUrl(),
         'address' => $coinremitterOrder['payment_address'],
         'crp_amount' => $coinremitterOrder['crypto_amount'],
         'payment_status' => $orderStatus[$coinremitterOrder['order_status']],
         'coin' => $coin,
         'total_paid' => number_format($coinremitterOrder['paid_crypto_amount'], 8, '.', ''),
         'total_pending' => number_format($coinremitterOrder['crypto_amount'] - $coinremitterOrder['paid_crypto_amount'], 8, '.', ''),
         'transactions' => [],
         'btnShow' => 0,
         'created_at' => $coinremitterOrder['created_at'],
         'expiry_date' => $expire_on,
        ];

        $sql = "SELECT * FROM `coinremitter_orders` WHERE `order_id` = ? LIMIT 1";
        $coinremitterOrder = $connection->fetchAll($sql, [$orderId]);
        if (empty($coinremitterOrder)) {
            return [];
        }
        $coinremitterOrder = $coinremitterOrder[0];
        $coinremitterOrder['transaction_meta'] = $coinremitterOrder['transaction_meta'] ? json_decode($coinremitterOrder['transaction_meta'], true) : [];

        if ($this->apiCall->isOrderCancelledOrClosed($order, $coinremitterOrder['order_status'])) {
            $cancelStatus = $statusCode['cancelled'];
            if (
                $coinremitterOrder['order_status'] != $cancelStatus
                && $coinremitterOrder['order_status'] != $statusCode['expired']
            ) {
                $sql = "UPDATE `coinremitter_orders` SET `order_status` = ? WHERE `payment_address` = ?";
                $connection->query($sql, [$cancelStatus, $address]);
            }
            $resultData['payment_status'] = $orderStatus[$cancelStatus];
            $resultData['transactions'] = $this->apiCall->prepareReturnTrxData($coinremitterOrder['transaction_meta']);
            return $resultData;
        }

        $sql = "SELECT * FROM `coinremitter_wallets` WHERE `coin_symbol` = ?";
        $wallet = $connection->fetchAll($sql, [$coin]);
        if (empty($wallet)) {
            return $resultData;
        }
        $wallet = $wallet[0];
        $credencial = [
         "x-api-key" => $wallet['api_key'],
         "x-api-password" => $wallet['password'],
        ];

        $transactionRes = $this->apiCall->getTransactionByAddress(["address" => $address], $credencial);
        if (!isset($transactionRes) || !$transactionRes['success']) {
            return $resultData;
        }
        $transactionData = $transactionRes['data'];
        $allTrx = $transactionData['transactions'] ?? [];

        $expireTimestamp = $expire_on != "" ? strtotime($expire_on) : 0;
        $date_diff = 0;
        if ($expireTimestamp > 0) {
            $current = strtotime(date("Y-m-d H:i:s"));
            $date_diff = $expireTimestamp - $current;
        }

        $hasUnconfirmedPreExpiry = $this->apiCall->hasUnconfirmedPreExpiryTransaction($allTrx, $expireTimestamp);
        $syncResult = $this->apiCall->syncAddressTransactions($coinremitterOrder, $allTrx, $expireTimestamp);
        $updateOrderRequired = $syncResult['update_required'];
        $trxMeta = $syncResult['trx_meta'];
        $total_paid = $syncResult['total_paid'];
        $total_fiat_paid = $syncResult['total_fiat_paid'];
        $status = $syncResult['status'];
        $resultData['transactions'] = $this->apiCall->prepareReturnTrxData($trxMeta);

        $shouldExpire = $this->apiCall->isInvoiceExpirable($status)
            && $expireTimestamp > 0
            && $date_diff < 1
            && !$hasUnconfirmedPreExpiry;

        if ($shouldExpire) {
            $this->orderManagement->cancel($orderId);
            $this->checkoutSession->clearQuote();
            $status = $statusCode['expired'];
            $updateOrderRequired = true;
        }

        if (!$updateOrderRequired) {
            return $resultData;
        }

        $trxMetaJson = json_encode($trxMeta);
        if ($coinremitterOrder['order_status'] == $statusCode['expired']) {
            $this->orderManagement->cancel($orderId);
            $this->checkoutSession->clearQuote();
            $status = $statusCode['expired'];
        }
        if ($status == $statusCode['paid'] || $status == $statusCode['over_paid']) {
            $this->apiCall->confirmOrder($orderId);
        }
        $sql = "UPDATE `coinremitter_orders` SET `paid_crypto_amount` = ?, `paid_fiat_amount` = ?, `order_status` = ?, `transaction_meta` = ? WHERE payment_address = ?";
        $connection->query($sql, [$total_paid, $total_fiat_paid, $status, $trxMetaJson, $coinremitterOrder['payment_address']]);

        $resultData['btnShow'] = 0;
        if ($status == $statusCode['under_paid'] || $status == $statusCode['pending']) {
            $resultData['btnShow'] = 1;
        }

        $resultData['payment_status'] = $orderStatus[$status];
        $resultData['total_paid'] = number_format($total_paid, 8, '.', '');
        $resultData['total_pending'] = number_format($coinremitterOrder['crypto_amount'] - $total_paid, 8, '.', '');
        $resultData['transactions'] = $this->apiCall->prepareReturnTrxData($trxMeta);
        return $resultData;
    }

    public function getBaseUrl()
    {

        $objectManager = \Magento\Framework\App\ObjectManager::getInstance();
        $storeManager = $objectManager->get('\Magento\Store\Model\StoreManagerInterface');
        return $storeManager->getStore()->getBaseUrl();
    }

    public function getTransactionsByAddress($param)
    {

        $api_base_url = $this->apiCall->getApiUrl();
        $data = $param;
        $url =  $api_base_url . "/" . $data['coin'] . "/get-transaction-by-address";

        $res = $this->apiCall->apiCaller($url, Request::METHOD_POST, $data);
        return $res;
    }

    public function getStoreConfig($_env)
    {
        $_val = $this->scopeConfig->getValue(
            $_env,
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE
        );
        return $_val;
    }
}
