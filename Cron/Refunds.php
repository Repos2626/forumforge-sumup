<?php

namespace ForumForge\SumUp\Cron;

use ForumForge\SumUp\Payment\SumUp;
use ForumForge\SumUp\Setup;

/**
 * SumUp doesn't notify the forum about refunds and chargebacks, so ask for them.
 */
class Refunds
{
	public const REGISTRY_KEY = 'ffSumUpRefunds';

	public static function run()
	{
		$registry = \XF::registry();
		$progress = $registry->get(self::REGISTRY_KEY);
		$progress = is_array($progress) ? $progress : [];

		// Inactive profiles too: purchases made with them can still be refunded.
		$profiles = \XF::finder('XF:PaymentProfile')
			->with('Provider')
			->where('provider_id', Setup::PROVIDER_ID)
			->fetch();

		$newProgress = [];
		foreach ($profiles AS $profileId => $profile)
		{
			$last = $progress[$profileId] ?? [];
			$newProgress[$profileId] = $last;

			$handler = $profile->Provider ? $profile->Provider->handler : null;
			if (!($handler instanceof SumUp))
			{
				continue;
			}

			try
			{
				$newProgress[$profileId] = $handler->checkRefunds($profile, $last, $error);
			}
			catch (\Throwable $e)
			{
				\XF::logException($e, true, 'SumUp: error checking for refunds: ');
				continue;
			}

			if ($error)
			{
				// At most one entry a day for each profile; the check is repeated every hour.
				$lastLogged = (int) ($last['error_logged'] ?? 0);
				if ($lastLogged < \XF::$time - 86400)
				{
					\XF::logError('SumUp: refunds could not be checked for the payment profile "' . $profile->title . '": ' . $error);
					$lastLogged = \XF::$time;
				}
				$newProgress[$profileId]['error_logged'] = $lastLogged;
			}
		}

		$registry->set(self::REGISTRY_KEY, $newProgress);
	}
}
