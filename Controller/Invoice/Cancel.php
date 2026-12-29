<?php

namespace Coinremitter\Checkout\Controller\Invoice;

use Magento\Framework\App\Action\Context;
use Zend\Http\Request;

class Cancel extends \Magento\Framework\App\Action\Action
{
    private $checkoutSession;
    protected $resultPageFactory;
    protected $_logger;
    protected $_appState;
    protected $orderManagement;
    protected $apiCall;
    protected $messageManager;

    public function __construct(
        \Magento\Framework\App\Action\Context $context,
        \Magento\Framework\View\Result\PageFactory $resultPageFactory,
        \Magento\Checkout\Model\Session $checkoutSession,
        \Coinremitter\Checkout\Logger\Logger $logger,
        \Magento\Framework\App\State $appState,
        \Coinremitter\Checkout\Model\Wallets\Api $apiCall,
        \Magento\Sales\Api\OrderManagementInterface $orderManagement,
        \Magento\Framework\Message\ManagerInterface $messageManager
    ) {
        $this->resultPageFactory = $resultPageFactory;
        $this->checkoutSession = $checkoutSession;
        $this->_logger = $logger;
        $this->_appState = $appState;
        $this->apiCall = $apiCall;
        $this->orderManagement = $orderManagement;
        $this->messageManager = $messageManager;
        parent::__construct($context);
    }
    public function execute()
    {
        $resultRedirect = $this->resultRedirectFactory->create();
        $resultRedirect->setPath('/');
        // return $this->resultPageFactory->create();
        if (!$this->getRequest()->getParam('order_id')) {
            return $resultRedirect;
        }

        $orderId = $this->getRequest()->getParam('order_id');
        $order = $this->getOrder($orderId);

        // strict ownership check instead of null != null loose comparison.
        if (!$this->isOrderOwner($order, $orderId)) {
            return $resultRedirect;
        }

        $order_status = $order->getStatus();

        if ($order_status == "canceled") {
            return $this->resultPageFactory->create();
        }

        $objectManager = \Magento\Framework\App\ObjectManager::getInstance();
        $resource = $objectManager->get('Magento\Framework\App\ResourceConnection');
        $connection = $resource->getConnection();
        $sql = "SELECT * FROM `coinremitter_orders` WHERE `order_id` = ?";
        $coinremitterOrder = $connection->fetchAll($sql, [$orderId]);

        if (empty($coinremitterOrder)) {
            return $resultRedirect;
        }

        $coinremitterOrder = $coinremitterOrder[0];

        if (!isset($coinremitterOrder['expiry_date']) || $coinremitterOrder['expiry_date'] == '') {
            return $resultRedirect;
        }

        $date_diff = 0;
        $current = strtotime(date("Y-m-d H:i:s"));
        $expire_on = (int)strtotime($coinremitterOrder['expiry_date']);
        if ($expire_on <= 0) {
            return $resultRedirect;
        }
        $date_diff = $expire_on - $current;
        if ($date_diff > 0) {
            return $resultRedirect;
        }


        $coin = $coinremitterOrder['coin_symbol'];
        $address = $coinremitterOrder['payment_address'];
        $sql = "SELECT * FROM `coinremitter_wallets` WHERE `coin_symbol` = ?";
        $wallet = $connection->fetchAll($sql, [$coin]);
        if (empty($wallet)) {
            return $resultRedirect;
        }
        $wallet = $wallet[0];
        $credencial = [
            "x-api-key" => $wallet['api_key'],
            "x-api-password" => $wallet['password'],
        ];
        $transactions = $this->apiCall->getTransactionByAddress(['address' => $address], $credencial);
        $this->_logger->info('Cancel : Transaction check for Order #' . $orderId . ' => ' . json_encode($transactions));
        if (!$transactions || !$transactions['success']) {
            return $resultRedirect;
        }
        $allTrx = $transactions['data']['transactions'] ?? [];
        if ($this->apiCall->hasUnconfirmedPreExpiryTransaction($allTrx, $expire_on)) {
            return $resultRedirect;
        }
        if (!$this->apiCall->isInvoiceExpirable($coinremitterOrder['order_status'])) {
            return $resultRedirect;
        }

        $syncResult = $this->apiCall->syncAddressTransactions($coinremitterOrder, $allTrx, $expire_on);
        if (!$this->apiCall->isInvoiceExpirable($syncResult['status'])) {
            if ($syncResult['update_required']) {
                $sql = "UPDATE `coinremitter_orders` SET `paid_crypto_amount` = ?, `paid_fiat_amount` = ?, `order_status` = ?, `transaction_meta` = ? WHERE `order_id` = ?";
                $connection->query(
                    $sql,
                    [
                        $syncResult['total_paid'],
                        $syncResult['total_fiat_paid'],
                        $syncResult['status'],
                        json_encode($syncResult['trx_meta']),
                        $orderId
                    ]
                );
            }
            if (in_array((int)$syncResult['status'], [$this->apiCall->orderStatusCode['paid'], $this->apiCall->orderStatusCode['over_paid']], true)) {
                $this->apiCall->confirmOrder($orderId);
                $resultRedirect->setPath('coinremitter/invoice/success', ['order_id' => $orderId]);
            }
            return $resultRedirect;
        }

        if (strtolower($order_status) == 'pending' || strtolower($order_status) == 'canceled') {
            $this->orderManagement->cancel($orderId);
            $this->checkoutSession->clearQuote();
            $expireStatus = $this->apiCall->orderStatusCode['expired'];
            $sql = "UPDATE `coinremitter_orders` SET `paid_crypto_amount` = ?, `paid_fiat_amount` = ?, `order_status` = ?, `transaction_meta` = ? WHERE `order_id` = ?";
            $connection->query(
                $sql,
                [
                    $syncResult['total_paid'],
                    $syncResult['total_fiat_paid'],
                    $expireStatus,
                    json_encode($syncResult['trx_meta']),
                    $orderId
                ]
            );
        }
        return $this->resultPageFactory->create();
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
            return $sessionCustomerId !== null
                && (int)$orderCustomerId === (int)$sessionCustomerId;
        }

        // Guest order: verify the session token written by CoinremitterRedirect.
        return $this->checkoutSession->getData('coinremitter_order_id_' . $orderId) === true;
    }
}
