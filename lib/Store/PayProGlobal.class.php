<?php

namespace Store;

class PayProGlobal {

	const PPG_URL = 'https://store.payproglobal.com';

	const STATUS_ID_ACTIVE     = 1;
	const STATUS_ID_SUSPENDED  = 2;
	const STATUS_ID_TERMINATED = 3;

	const ORDER_STATUS_ID_REFUNDED   = 3;
	const ORDER_STATUS_ID_CHARGEBACK = 4;

	private $mAccountId;
	private $mSecretKey;

	function __construct($accountId, $secretKey) {
		$this->mAccountId = $accountId;
		$this->mSecretKey = $secretKey;
	}

	private function apiCall($method, $url, $body=null, $expectedStatusCode=200, $header=null) {
		$ch = curl_init();
		curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
		curl_setopt($ch, CURLOPT_URL, $url);
		curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
		curl_setopt($ch, CURLOPT_TIMEOUT, 15);
		#curl_setopt($ch, CURLOPT_VERBOSE, true);
		curl_setopt($ch, CURLOPT_HTTPHEADER,
			$header===null ? [
				'Content-Type: application/json',
			] : $header
		);

		$response = curl_exec($ch);
		if($response === false)
			throw new \RuntimeException('Connection error: '.curl_error($ch));

		$statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		curl_close($ch);

		$json = json_decode($response, true);

		if($expectedStatusCode && $statusCode !== $expectedStatusCode) {
			$errorMessage = $response;
			if(!empty($json) && !empty($json['errors']))
				$errorMessage = json_encode($json['errors']);
			throw new \RuntimeException('Unexpected status code '.$statusCode.': '.$errorMessage);
		}

		if(!isset($json['response']))
			throw new \RuntimeException('Missing "response" in JSON');
		return $json['response'];
	}

	function getOrders() {
		$list = [];
		$index = 0;
		do {
			$result = $this->apiCall('POST', self::PPG_URL.'/api/Orders/GetList', json_encode([
				'vendorAccountId' => $this->mAccountId,
				'apiSecretKey' => $this->mSecretKey,
				'skip' => $index,
			]));
			$index += count($result['orders'] ?? []);
			$list = array_merge($list, $result);
		} while(count($result['orders'] ?? []) > 0);
		return $list;
	}
	function getOrder($id) {
		return $this->apiCall('POST', self::PPG_URL.'/api/Orders/GetOrderDetails', json_encode([
			'vendorAccountId' => $this->mAccountId,
			'apiSecretKey' => $this->mSecretKey,
			'orderId' => $id,
		]));
	}

	function getSubscriptions($search=[]) {
		$list = [];
		$index = 0;
		do {
			$result = $this->apiCall('POST', self::PPG_URL.'/api/Subscriptions/GetList', json_encode([
				'vendorAccountId' => $this->mAccountId,
				'apiSecretKey' => $this->mSecretKey,
				'skip' => $index,
				'search' => (object) $search,
			]));
			$index += count($result ?? []);
			$list = array_merge($list, $result);
		} while(count($result ?? []) > 0);
		return $list;
	}
	function getSubscription($id) {
		return $this->apiCall('POST', self::PPG_URL.'/api/Subscriptions/GetSubscriptionDetails', json_encode([
			'vendorAccountId' => $this->mAccountId,
			'apiSecretKey' => $this->mSecretKey,
			'subscriptionId' => $id,
			'dateFormat' => 'a', // yyyy-MM-ddTHH:mm:ss.fff
		]));
	}

	private static function isSubscriptionValid($subDetails) {
		$status = $subDetails['status'] ?? '';
		if($status === 'Active') return true;
		if($status !== 'Suspended' && $status !== 'Terminated') return false;

		// no remaining access time if the latest order was refunded
		$orders = $subDetails['orders'] ?? [];
		if(empty($orders)) return false;
		$latestOrder = array_column($orders, null, 'id')[max(array_column($orders, 'id'))];
		if(in_array($latestOrder['orderStatusId'] ?? 0, [self::ORDER_STATUS_ID_REFUNDED, self::ORDER_STATUS_ID_CHARGEBACK]))
			return false;

		// cancelled subscriptions remain usable until the end of the already paid period
		$paidUntil = strtotime($subDetails['nextPayment'] ?? '');
		return $paidUntil !== false && time() < $paidUntil;
	}

	function checkPayProGlobal($email, $productId) {
		if(empty($email)) return false;
		try {
			// let the API filter by customer, so that we do not need to load all subscriptions
			$subscriptions = $this->getSubscriptions([
				'customerEmail' => $email,
				'statusIds' => [self::STATUS_ID_ACTIVE, self::STATUS_ID_SUSPENDED, self::STATUS_ID_TERMINATED],
			]);
			foreach($subscriptions as $sub) {
				$subDetails = $this->getSubscription($sub['id']);
				if(!self::isSubscriptionValid($subDetails)) continue;
				if(($subDetails['productId']??0) !== $productId) continue;

				// do not rely on the API filter only, ensure that this is really the customer's subscription
				if(empty($subDetails['orders'])) continue;
				$order = $this->getOrder($subDetails['orders'][0]['id']);
				if(strcasecmp($order['customer']['email']??'', $email) === 0)
					return true;
			}
		} catch(\RuntimeException $e) {
			error_log('PayProGlobal: '.$e->getMessage());
		}
		return false;
	}

}
