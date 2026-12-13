<?php

namespace ForumForge\SumUp\Payment;

use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use XF\Entity\PaymentProfile;
use XF\Entity\PurchaseRequest;
use XF\Http\Request;
use XF\Mvc\Controller;
use XF\Payment\AbstractProvider;
use XF\Payment\CallbackState;
use XF\Purchasable\Purchase;

/**
 * SumUp hosted checkout.
 *
 * 1. initiatePayment: a SumUp checkout is created for the purchase request (checkout_reference = request key) and the
 *    buyer is sent to SumUp's hosted payment page.
 * 2. SumUp tells us when the checkout's status changes (a POST to payment_callback.php, which carries only the checkout
 *    id), and the buyer comes back to purchase/process. Neither is trusted: both fetch the checkout from SumUp's API
 *    with the profile's secret key and only a PAID checkout whose reference, amount and currency match is completed.
 * 3. Whichever arrives first completes the purchase; the other finds the transaction already logged and stops.
 */
class SumUp extends AbstractProvider
{
	protected const API = 'https://api.sumup.com';

	/** Currencies SumUp checkouts accept. */
	protected const CURRENCIES = ['BRL', 'CHF', 'CLP', 'COP', 'CZK', 'DKK', 'EUR', 'GBP', 'HRK', 'HUF', 'NOK', 'PLN', 'RON', 'SEK', 'USD'];

	public function getTitle()
	{
		return 'SumUp';
	}

	public function getApiEndpoint()
	{
		return self::API;
	}

	public function verifyConfig(array &$options, &$errors = [])
	{
		$options['api_key'] = trim((string) ($options['api_key'] ?? ''));
		$options['merchant_code'] = strtoupper(trim((string) ($options['merchant_code'] ?? '')));

		if ($options['api_key'] === '' || $options['merchant_code'] === '')
		{
			$errors[] = \XF::phrase('ffsumup_enter_api_key_and_merchant_code');
			return false;
		}
		if (!str_starts_with($options['api_key'], 'sup_sk_'))
		{
			$errors[] = \XF::phrase('ffsumup_api_key_should_start_sup_sk');
			return false;
		}

		// Check the key works for this merchant (and note whether it's a sandbox account).
		$merchant = $this->api('GET', '/v1/merchants/' . rawurlencode($options['merchant_code']), $options['api_key'], [], $error);
		if (!$merchant && !str_starts_with((string) $error, 'HTTP 401'))
		{
			// The key may not be allowed to read the merchant profile: check it can reach the API at all instead.
			if ($this->api('GET', '/v0.1/me', $options['api_key'], [], $meError) !== null)
			{
				$merchant = ['sandbox' => null];
			}
		}
		if ($merchant === null)
		{
			$errors[] = \XF::phrase('ffsumup_could_not_check_key_x', ['error' => $error]);
			return false;
		}
		$options['sandbox'] = array_key_exists('sandbox', $merchant) && $merchant['sandbox'] === null ? -1 : (!empty($merchant['sandbox']) ? 1 : 0); // -1: couldn't tell
		$options['merchant_currency'] = (string) ($merchant['default_currency'] ?? '');

		return true;
	}

	public function verifyCurrency(PaymentProfile $paymentProfile, $currencyCode)
	{
		$currencyCode = strtoupper((string) $currencyCode);
		// SumUp only takes payments in the account's own currency (it answers "Given currency differs from merchant's
		// country currency" otherwise), so when that's known, only allow it.
		$accountCurrency = strtoupper((string) ($paymentProfile->options['merchant_currency'] ?? ''));
		if ($accountCurrency !== '')
		{
			return $currencyCode === $accountCurrency;
		}
		return in_array($currencyCode, self::CURRENCIES, true);
	}

	public function supportsRecurring(PaymentProfile $paymentProfile, $unit, $amount, &$result = self::ERR_NO_RECURRING)
	{
		// One-off payments only: SumUp's hosted checkout doesn't do subscriptions.
		$result = self::ERR_NO_RECURRING;
		return false;
	}

	public function initiatePayment(Controller $controller, PurchaseRequest $purchaseRequest, Purchase $purchase)
	{
		$options = $purchase->paymentProfile->options;
		$router = \XF::app()->router('public');

		$body = [
			'checkout_reference' => $purchaseRequest->request_key,
			'amount' => round((float) $purchase->cost, 2),
			'currency' => strtoupper($purchase->currency),
			'merchant_code' => $options['merchant_code'],
			'description' => mb_substr((string) $purchase->title, 0, 250),
			'return_url' => $this->getCallbackUrl() . '&request_key=' . urlencode($purchaseRequest->request_key),
			'redirect_url' => $router->buildLink('canonical:purchase/process', null, ['request_key' => $purchaseRequest->request_key]),
			'hosted_checkout' => ['enabled' => true],
		];

		$checkout = $this->api('POST', '/v0.1/checkouts', $options['api_key'], $body, $error);
		if (!$checkout || empty($checkout['hosted_checkout_url']) || empty($checkout['id']))
		{
			\XF::logError('SumUp: could not create a checkout: ' . $error);
			throw $controller->exception($controller->error(\XF::phrase('ffsumup_could_not_start_payment')));
		}

		$purchaseRequest->provider_metadata = (string) $checkout['id'];
		$purchaseRequest->save();

		return $controller->redirect((string) $checkout['hosted_checkout_url']);
	}

	/**
	 * The buyer is back from SumUp (purchase/process). Complete the purchase now if the checkout is paid, so the
	 * upgrade is there straight away rather than when the notification arrives.
	 */
	public function processPayment(Controller $controller, PurchaseRequest $purchaseRequest, PaymentProfile $paymentProfile, Purchase $purchase)
	{
		$checkoutId = (string) $purchaseRequest->provider_metadata;
		if ($checkoutId === '')
		{
			return $controller->redirect($purchase->cancelUrl);
		}

		$this->lock($purchaseRequest->request_key);

		$state = new CallbackState();
		$state->requestKey = $purchaseRequest->request_key;
		$state->purchaseRequest = $purchaseRequest;
		$state->paymentProfile = $paymentProfile;
		$state->checkoutId = $checkoutId;
		$state->source = 'return';
		$this->loadCheckout($state);

		$status = (string) ($state->checkout['status'] ?? '');
		if ($status === 'PAID')
		{
			if ($this->validateCallback($state) && $this->validateTransaction($state)
				&& $this->validatePurchasableHandler($state) && $this->validatePurchaser($state) && $this->validateCost($state))
			{
				$this->getPaymentResult($state);
				$this->completeTransaction($state);
			}
			if ($state->logType)
			{
				$this->log($state);
			}
			return $controller->redirect($purchase->returnUrl);
		}

		if ($status === 'PENDING')
		{
			// e.g. a bank still confirming it: the notification completes it when it's done.
			return $controller->message(\XF::phrase('ffsumup_payment_still_processing'));
		}

		// FAILED, EXPIRED or not found: back to where the purchase started.
		return $controller->redirect($purchase->cancelUrl, \XF::phrase('ffsumup_payment_not_completed'));
	}

	public function setupCallback(Request $request)
	{
		$state = new CallbackState();
		$state->source = 'webhook';

		$payload = json_decode((string) $request->getInputRaw(), true);
		$state->eventType = is_array($payload) ? (string) ($payload['event_type'] ?? '') : '';
		$state->checkoutId = is_array($payload) ? (string) ($payload['id'] ?? '') : '';
		$state->requestKey = $request->filter('request_key', 'str');

		if ($state->requestKey !== '')
		{
			$state->purchaseRequest = \XF::em()->findOne(PurchaseRequest::class, ['request_key' => $state->requestKey]);
		}

		if ($state->eventType === 'CHECKOUT_STATUS_CHANGED' && $state->checkoutId !== '' && $state->getPurchaseRequest())
		{
			$this->lock($state->requestKey);
			$this->loadCheckout($state);
		}

		return $state;
	}

	public function validateCallback(CallbackState $state)
	{
		if ($state->source === 'webhook' && $state->eventType !== 'CHECKOUT_STATUS_CHANGED')
		{
			$state->logType = 'info';
			$state->logMessage = 'Ignored SumUp event: ' . ($state->eventType ?: '(none)');
			$state->httpCode = 200; // unknown events are acknowledged and ignored, as SumUp asks
			return false;
		}

		$purchaseRequest = $state->getPurchaseRequest();
		if (!$purchaseRequest)
		{
			$state->logType = 'error';
			$state->logMessage = 'Notification does not contain a recognised purchase request.';
			$state->httpCode = 200; // nothing SumUp can fix by retrying
			return false;
		}

		$checkout = $state->checkout;
		if (!is_array($checkout))
		{
			$state->logType = 'error';
			$state->logMessage = 'Could not fetch the checkout from SumUp: ' . ($state->apiError ?: 'unknown error');
			$state->httpCode = 503; // let SumUp try again later
			return false;
		}

		// The checkout must be the one made for this purchase request.
		if ((string) ($checkout['checkout_reference'] ?? '') !== $purchaseRequest->request_key
			|| (string) ($checkout['id'] ?? '') !== (string) $purchaseRequest->provider_metadata)
		{
			$state->logType = 'error';
			$state->logMessage = 'SumUp checkout does not match this purchase request.';
			$state->httpCode = 200;
			return false;
		}

		$state->transactionId = (string) ($checkout['transaction_code'] ?? '');
		if ($state->transactionId === '')
		{
			foreach ((array) ($checkout['transactions'] ?? []) as $t)
			{
				if (($t['status'] ?? '') === 'SUCCESSFUL' && !empty($t['transaction_code']))
				{
					$state->transactionId = (string) $t['transaction_code'];
				}
			}
		}

		return true;
	}

	public function validateTransaction(CallbackState $state)
	{
		if (($state->checkout['status'] ?? '') !== 'PAID')
		{
			$state->logType = 'info';
			$state->logMessage = 'SumUp checkout is ' . ($state->checkout['status'] ?? 'unknown') . '. No action to take.';
			$state->httpCode = 200;
			return false;
		}
		if ($state->transactionId === '')
		{
			$state->logType = 'error';
			$state->logMessage = 'Paid SumUp checkout has no transaction code.';
			$state->httpCode = 200;
			return false;
		}
		return parent::validateTransaction($state);
	}

	public function validateCost(CallbackState $state)
	{
		$purchaseRequest = $state->getPurchaseRequest();
		$checkout = $state->checkout;

		$amountOk = abs((float) ($checkout['amount'] ?? 0) - (float) $purchaseRequest->cost_amount) < 0.005;
		$currencyOk = strtoupper((string) ($checkout['currency'] ?? '')) === strtoupper((string) $purchaseRequest->cost_currency);
		if (!$amountOk || !$currencyOk)
		{
			$state->logType = 'error';
			$state->logMessage = 'Invalid cost amount';
			return false;
		}
		return true;
	}

	/**
	 * XenForo catches \Exception around the receipt email but not \Error (e.g. another add-on's broken mailer class),
	 * which would stop the payment being logged: then SumUp's retries could apply the purchase again. So anything that
	 * goes wrong AFTER the purchase is applied is logged and the payment still recorded. A failure in applying the
	 * purchase itself is not caught: it must not be logged as a completed payment, so SumUp's retry can apply it.
	 */
	public function completeTransaction(CallbackState $state)
	{
		if ($state->paymentResult !== CallbackState::PAYMENT_RECEIVED)
		{
			parent::completeTransaction($state);
			return;
		}

		$handler = $state->getPurchasableHandler();
		$handler->completePurchase($state);

		try
		{
			$handler->sendPaymentReceipt($state);
		}
		catch (\Throwable $e)
		{
			\XF::logException($e, false, 'SumUp: error sending the payment receipt: ');
		}

		try
		{
			$handler->postCompleteTransaction($state);
		}
		catch (\Throwable $e)
		{
			\XF::logException($e, false, 'SumUp: error after the purchase was completed: ');
			if (!$state->logType)
			{
				$state->logType = 'payment';
				$state->logMessage = 'Payment received; an error followed (see the server error log).';
			}
		}
	}

	public function getPaymentResult(CallbackState $state)
	{
		if (($state->checkout['status'] ?? '') === 'PAID')
		{
			$state->paymentResult = CallbackState::PAYMENT_RECEIVED;
		}
	}

	public function prepareLogData(CallbackState $state)
	{
		$checkout = is_array($state->checkout) ? $state->checkout : [];
		$state->logDetails = [
			'source' => $state->source,
			'event_type' => $state->eventType,
			'checkout_id' => $state->checkoutId,
			'status' => $checkout['status'] ?? null,
			'amount' => $checkout['amount'] ?? null,
			'currency' => $checkout['currency'] ?? null,
			'transaction_code' => $state->transactionId,
			'checkout_reference' => $checkout['checkout_reference'] ?? null,
		];
	}

	/** Fetch the checkout from SumUp with the purchase's payment profile key. */
	protected function loadCheckout(CallbackState $state): void
	{
		$profile = $state->getPaymentProfile();
		if (!$profile || $profile->provider_id !== $this->providerId)
		{
			$state->apiError = 'payment profile not found';
			return;
		}
		$state->checkout = $this->api('GET', '/v0.1/checkouts/' . rawurlencode((string) $state->checkoutId), (string) ($profile->options['api_key'] ?? ''), [], $error);
		$state->apiError = $error;
	}

	/**
	 * Hold a lock for this purchase request until the request ends, so the buyer's return and SumUp's notification
	 * can't both complete the same payment.
	 */
	protected function lock(string $requestKey): void
	{
		try
		{
			\XF::db()->fetchOne('SELECT GET_LOCK(?, 15)', 'ffsumup_' . $requestKey);
		}
		catch (\Exception $e)
		{
			// not essential
		}
	}

	/**
	 * @return array<string, mixed>|null
	 */
	protected function api(string $method, string $path, string $apiKey, array $body, ?string &$error = null): ?array
	{
		$error = null;
		try
		{
			$options = [
				'headers' => ['Authorization' => 'Bearer ' . $apiKey, 'Accept' => 'application/json'],
				'timeout' => 20,
				'connect_timeout' => 10,
			];
			if ($body)
			{
				$options['json'] = $body;
			}
			$response = \XF::app()->http()->client()->request($method, self::API . $path, $options);
			$data = json_decode((string) $response->getBody(), true);
			return is_array($data) ? $data : null;
		}
		catch (RequestException $e)
		{
			$res = $e->getResponse();
			$data = $res ? json_decode((string) $res->getBody(), true) : null;
			$error = ($res ? 'HTTP ' . $res->getStatusCode() . ': ' : '')
				. (is_array($data) ? (string) ($data['message'] ?? $data['error_message'] ?? $data['detail'] ?? $data['title'] ?? json_encode($data)) : $e->getMessage());
			return null;
		}
		catch (GuzzleException $e)
		{
			$error = $e->getMessage();
			return null;
		}
	}
}
