<?php

namespace Coinremitter\Checkout\Controller\Invoice;

use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\View\Result\PageFactory;
use Coinremitter\Checkout\Model\Wallets\Api;

class PaymentHistory extends Action
{

    protected $_resultPageFactory;
    protected $_resultJsonFactory;
    protected $apiCall;
    protected $orderStatusCode;
    protected $orderStatus;
    protected $orderManagement;
    protected $_logger;

    public function __construct(
        Context $context,
        PageFactory $resultPageFactory,
        JsonFactory $resultJsonFactory,
        \Coinremitter\Checkout\Logger\Logger $logger,
        \Magento\Sales\Api\OrderManagementInterface $orderManagement,
        Api $apiCall
    ) {

        $this->_resultPageFactory = $resultPageFactory;
        $this->_resultJsonFactory = $resultJsonFactory;
        $this->apiCall = $apiCall;
        $this->_logger = $logger;
        $this->orderStatusCode = $apiCall->orderStatusCode;
        $this->orderStatus = $apiCall->orderStatus;
        $this->orderManagement = $orderManagement;
        parent::__construct($context);
    }

    public function execute()
    {

        $resultJson = $this->_resultJsonFactory->create();

        $address = $this->getRequest()->getParam("address");

        if ($address == '') {
            $resultJson->setData(['flag' => 0, 'msg' => 'Address is required.']);
            return $resultJson;
        }


        $objectManager = \Magento\Framework\App\ObjectManager::getInstance();
        $resource = $objectManager->get('Magento\Framework\App\ResourceConnection');
        $connection = $resource->getConnection();

        $sql = "SELECT * FROM `coinremitter_orders` WHERE `payment_address` = ?";
        $orderData = $connection->fetchAll($sql, [$address]);


        if (empty($orderData)) {
            $resultJson->setData(['flag' => 0, 'msg' => 'Invalid address.']);
            return $resultJson;
        }

        $orderData = $orderData[0];
        $order = $this->getOrder($orderData['order_id']);

        // Strict ownership check instead of null != null loose comparison.
        if (!$this->isOrderOwner($order, $orderData['order_id'])) {
            $this->_logger->info('PaymentHistory : Unauthorized access attempt for order ' . $orderData['order_id']);
            $resultJson->setData(['flag' => 0, 'msg' => 'Unauthorize request.']);
            return $resultJson;
        }

        if (!$order || !$order->getId()) {
            $resultJson->setData(['flag' => 0, 'msg' => 'Order not found.']);
            return $resultJson;
        }

        $orderData['transaction_meta'] = $orderData['transaction_meta'] ? json_decode($orderData['transaction_meta'], true) : [];
        $orderStatus = $orderData['order_status'];

        $expire_on = $orderData['expiry_date'];
        $date_diff = 0;
        if ($expire_on != "") {
            $current = strtotime(date("Y-m-d H:i:s"));
            $expire_on = strtotime($expire_on);
            $date_diff = $expire_on - $current;
            $expire_on = date("Y-m-d H:i:s", $expire_on);
        }
        $returnJson = [
            'flag' => 1,
            'msg' => 'success',
            'data' => [
                "order_id" => $orderData['order_id'],
                "now_time" => date('Y-m-d, H:i:s'),
                "coin_symbol" => $orderData['coin_symbol'],
                "status" => $this->apiCall->orderStatus[$orderStatus],
                "status_code" => $orderStatus,
                "transactions" => $this->apiCall->prepareReturnTrxData($orderData['transaction_meta']),
                "paid_amount" => $orderData['paid_crypto_amount'],
                "pending_amount" => number_format($orderData['crypto_amount'] - $orderData['paid_crypto_amount'], 8, '.', ''),
                "expire_on" => $expire_on,
            ]
        ];

        if ($this->apiCall->isOrderCancelledOrClosed($order, $orderStatus)) {
            $cancelStatus = $this->orderStatusCode['cancelled'];
            if (
                $orderStatus != $cancelStatus
                && $orderStatus != $this->orderStatusCode['expired']
            ) {
                $sql = "UPDATE `coinremitter_orders` SET `order_status` = ? WHERE `payment_address` = ?";
                $connection->query($sql, [$cancelStatus, $address]);
            }
            $this->_logger->info('PaymentHistory : Order #' . $orderData['order_id'] . ' is canceled or closed. Skipping payment update.');
            $returnJson['flag'] = 0;
            $returnJson['msg'] = 'Order is canceled or closed.';
            $returnJson['data']['status'] = $this->orderStatus[$cancelStatus];
            $returnJson['data']['status_code'] = $cancelStatus;
            $resultJson->setData($returnJson);
            return $resultJson;
        }

        if ($orderStatus == $this->orderStatusCode['expired']) {
            $resultJson->setData($returnJson);
            return $resultJson;
        }

        $sql = "SELECT * FROM `coinremitter_wallets` WHERE `coin_symbol` = ?";
        $walletData = $connection->fetchAll($sql, [$orderData['coin_symbol']]);

        if (empty($walletData)) {
            $resultJson->setData($returnJson);
            return $resultJson;
        }

        $walletData = $walletData[0];

        $credencials = [
            "x-api-key" => $walletData['api_key'],
            "x-api-password" => $walletData['password']
        ];

        $transactionsRes = $this->apiCall->getTransactionByAddress(['address' => $address], $credencials);

        if (!isset($transactionsRes) || !$transactionsRes['success']) {
            $resultJson->setData($returnJson);
            return $resultJson;
        }

        $allTrx = $transactionsRes['data']['transactions'] ?? [];
        $expireTimestamp = !empty($orderData['expiry_date']) ? strtotime($orderData['expiry_date']) : 0;
        $hasUnconfirmedPreExpiry = $this->apiCall->hasUnconfirmedPreExpiryTransaction($allTrx, $expireTimestamp);

        $syncResult = $this->apiCall->syncAddressTransactions($orderData, $allTrx, $expireTimestamp);
        $updateOrderRequired = $syncResult['update_required'];
        $trxMeta = $syncResult['trx_meta'];
        $total_paid = $syncResult['total_paid'];
        $total_fiat_paid = $syncResult['total_fiat_paid'];
        $status = $syncResult['status'];

        $shouldExpire = $this->apiCall->isInvoiceExpirable($status)
            && $expireTimestamp > 0
            && $date_diff < 1
            && !$hasUnconfirmedPreExpiry;

        if ($shouldExpire) {
            $this->_logger->info('PaymentHistory : Order #' . $orderData['order_id'] . ' reached expiry date (' . $expire_on . ') with status ' . $this->orderStatus[$status] . ' and no unconfirmed pre-expiry transactions. Expiring order.');
            $status = $this->orderStatusCode['expired'];
            $updateOrderRequired = true;
            $this->orderManagement->cancel($orderData['order_id']);
        } elseif (!$updateOrderRequired) {
            $resultJson->setData($returnJson);
            return $resultJson;
        }

        $trxMetaJson = json_encode($trxMeta);
        $sql = "UPDATE `coinremitter_orders` SET `paid_crypto_amount` = ?, `paid_fiat_amount` = ?, `order_status` = ?, `transaction_meta` = ? WHERE payment_address = ?";
        $connection->query($sql, [$total_paid, $total_fiat_paid, $status, $trxMetaJson, $orderData['payment_address']]);

        if (
            in_array((int)$status, [$this->orderStatusCode['paid'], $this->orderStatusCode['over_paid']], true)
            && !in_array((int)$orderStatus, [$this->orderStatusCode['paid'], $this->orderStatusCode['over_paid']], true)
        ) {
            $this->apiCall->confirmOrder($orderData['order_id']);
        }

        $returnJson['data']['status'] = $this->orderStatus[$status];
        $returnJson['data']['status_code'] = $status;
        $returnJson['data']['transactions'] = $this->apiCall->prepareReturnTrxData($trxMeta);
        $returnJson['data']['paid_amount'] = $total_paid;
        $returnJson['data']['pending_amount'] = number_format($orderData['crypto_amount'] - $total_paid, 8, '.', '');
        $resultJson->setData($returnJson);
        return $resultJson;
    }

    public function getOrder($_order_id)
    {

        $objectManager = \Magento\Framework\App\ObjectManager::getInstance();
        $order = $objectManager->create('Magento\Sales\Api\Data\OrderInterface')->load($_order_id);
        return $order;
    }

    /**
     * Strict, null-safe order ownership check.
     *
     * For authenticated users: compares integer customer IDs with strict equality.
     * For guest orders (customer_id IS NULL): verifies the session ownership token that
     * CoinremitterRedirect stores immediately after creating the invoice.  This prevents
     * the null != null PHP loose-equality bypass (CVE-A) where every unauthenticated
     * visitor passes the check for every guest order.
     *
     * @param \Magento\Sales\Api\Data\OrderInterface $order
     * @param int|string $orderId
     * @return bool
     */
    private function isOrderOwner($order, $orderId): bool
    {
        $orderCustomerId = $order->getCustomerId();

        if ($orderCustomerId !== null) {
            // Authenticated order: strict integer comparison — no type coercion.
            $objectManager = \Magento\Framework\App\ObjectManager::getInstance();
            $customerSession = $objectManager->get('Magento\Customer\Model\Session');
            $sessionCustomerId = $customerSession->getCustomer()->getId();
            $isOwner = ($sessionCustomerId !== null && (int)$orderCustomerId === (int)$sessionCustomerId);

            return $isOwner;
        }

        // Guest order: verify the session token written by CoinremitterRedirect.
        $objectManager = \Magento\Framework\App\ObjectManager::getInstance();
        $checkoutSession = $objectManager->get('Magento\Checkout\Model\Session');
        $hasToken = ($checkoutSession->getData('coinremitter_order_id_' . $orderId) === true);

        return $hasToken;
    }
}
