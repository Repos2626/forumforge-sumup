<?php

namespace ForumForge\SumUp;

use XF\AddOn\AbstractSetup;
use XF\AddOn\StepRunnerInstallTrait;
use XF\AddOn\StepRunnerUninstallTrait;
use XF\AddOn\StepRunnerUpgradeTrait;

class Setup extends AbstractSetup
{
	use StepRunnerInstallTrait;
	use StepRunnerUpgradeTrait;
	use StepRunnerUninstallTrait;

	public const PROVIDER_ID = 'ffsumup';

	// Versions before 1.1.0 were installed under this add-on ID and payment provider ID.
	public const OLD_ADDON_ID = 'Gavo/SumUp';
	public const OLD_PROVIDER_ID = 'gavosumup';

	public function installStep1()
	{
		$this->db()->insert('xf_payment_provider', [
			'provider_id' => self::PROVIDER_ID,
			'provider_class' => 'ForumForge\SumUp:SumUp',
			'addon_id' => 'ForumForge/SumUp',
		], false, 'provider_class = VALUES(provider_class), addon_id = VALUES(addon_id)');
	}

	/**
	 * Takes over an install of the old Gavo/SumUp add-on: its payment profiles, purchase
	 * requests and logs move to the new provider ID, and the old add-on is removed without
	 * running its uninstaller (which would delete the payment profiles).
	 */
	public function installStep2()
	{
		$db = $this->db();

		if ($db->fetchOne('SELECT 1 FROM xf_payment_provider WHERE provider_id = ?', self::OLD_PROVIDER_ID))
		{
			foreach (['xf_payment_profile', 'xf_purchase_request', 'xf_payment_provider_log'] AS $table)
			{
				$db->update($table, ['provider_id' => self::PROVIDER_ID], 'provider_id = ?', self::OLD_PROVIDER_ID);
			}
			$db->delete('xf_payment_provider', 'provider_id = ?', self::OLD_PROVIDER_ID);
		}

		if ($db->fetchOne('SELECT 1 FROM xf_addon WHERE addon_id = ?', self::OLD_ADDON_ID))
		{
			$db->delete('xf_addon', 'addon_id = ?', self::OLD_ADDON_ID);
			\XF::app()->addOnDataManager()->enqueueRemoveAddOnData(self::OLD_ADDON_ID);
		}
	}

	public function uninstallStep1()
	{
		// Payment profiles using SumUp stop working once the provider is gone, so they're removed too (purchase logs are kept).
		$this->db()->delete('xf_payment_profile', 'provider_id = ?', self::PROVIDER_ID);
		$this->db()->delete('xf_payment_provider', 'provider_id = ?', self::PROVIDER_ID);

		\XF::registry()->delete(Cron\Refunds::REGISTRY_KEY);
	}
}
