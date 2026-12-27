<?php

namespace Store;

use Store\Util\JsonWebToken as JsonWebToken;

class PlayStore {

	const TOKEN_URL        = 'https://www.googleapis.com/oauth2/v4/token';
	const PLAYSTORE_URL    = 'https://androidpublisher.googleapis.com';

	const TOKEN_CACHE_PATH = '/tmp/google-token-cache';

	private $mAuthConfig;

	function __construct($authConfig) {
		$this->mAuthConfig = $authConfig;
	}

	private function getTokenCachePath() {
		// separate cache per service account, since multiple instances may run on the same server
		return self::TOKEN_CACHE_PATH.'-'.hash('sha256', $this->mAuthConfig).'.json';
	}
	private function aquireAccessToken() {
		// restore cached token
		$cachePath = $this->getTokenCachePath();
		if(is_readable($cachePath)) {
			$token = json_decode(file_get_contents($cachePath), true);
			// use it if valid and not (nearly) expired
			if(!empty($token['access_token'])
			&& !empty($token['expires_in'])
			&& !empty($token['created'])
			&& time() < $token['created']+$token['expires_in']-60)
				return $token['access_token'];
		}
		// otherwise, get and cache a new token
		$token = $this->getAccessToken();
		$this->cacheAccessToken($cachePath, $token);
		return $token['access_token'];
	}
	private function cacheAccessToken($cachePath, $token) {
		// tempnam() creates the file with 0600 permissions, so that other users cannot read the token
		// rename() ensures that parallel requests never read a partially written file
		$tmpPath = tempnam(dirname($cachePath), 'google-token-');
		if($tmpPath === false
		|| file_put_contents($tmpPath, json_encode($token)) === false
		|| !rename($tmpPath, $cachePath)) {
			error_log('Unable to write Google access token cache '.$cachePath);
			if($tmpPath !== false && file_exists($tmpPath)) unlink($tmpPath);
		}
	}
	private function getAccessToken() {
		$creds = json_decode($this->mAuthConfig, true);
		$jwt = JsonWebToken::generateJwt('RS256',
			$creds['private_key'], $creds['private_key_id'], $creds['client_email'],
			'https://www.googleapis.com/oauth2/v4/token',
			null,
			'https://www.googleapis.com/auth/androidpublisher',
		);

		$token = $this->apiCall('POST', self::TOKEN_URL, http_build_query([
			'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
			'assertion' => $jwt,
		]), 200, []);
		if(empty($token['access_token'])
		|| empty($token['expires_in']))
			throw new \RuntimeException('Unexpected response from Google OAuth API');
		$token['created'] = time();
		return $token;
	}
	private function apiCall($method, $url, $body=null, $expectedStatusCode=200, $header=null) {
		$ch = curl_init();
		curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
		curl_setopt($ch, CURLOPT_URL, $url);
		curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		#curl_setopt($ch, CURLOPT_VERBOSE, true);
		curl_setopt($ch, CURLOPT_HTTPHEADER,
			$header===null ? [
				'Authorization: Bearer '.$this->aquireAccessToken(),
				'Content-Type: application/json',
			] : $header
		);

		$response = curl_exec($ch);
		$statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		curl_close($ch);

		$json = json_decode($response, true);

		if($expectedStatusCode && $statusCode !== $expectedStatusCode) {
			$errorMessage = $response;
			if(!empty($json) && !empty($json['error']['message'])
			&& is_string($json['error']['message']))
				$errorMessage = $json['error']['message'];
			throw new \RuntimeException('Unexpected status code '.$statusCode.': '.$errorMessage);
		}

		return $json;
	}

	function checkPlayStore($token, $appId, $productId) {
		try {
			$purchase = $this->apiCall('GET',
				self::PLAYSTORE_URL.'/androidpublisher/v3/applications/'.urlencode($appId).'/purchases/subscriptionsv2/tokens/'.urlencode($token)
			);
			foreach(($purchase['lineItems'] ?? []) as $item) {
				if(($item['productId'] ?? null) === $productId) {
					$expiryTimeUnix = strtotime($item['expiryTime'] ?? 0);
					return (time() < $expiryTimeUnix);
				}
			}
		} catch(\RuntimeException $e) {
			error_log($e->getMessage());
		}
		return false;
	}

}
