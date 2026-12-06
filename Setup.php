<?php

namespace Gavo\SumUp;

use XF\AddOn\AbstractSetup;
use XF\AddOn\StepRunnerInstallTrait;
use XF\AddOn\StepRunnerUninstallTrait;
use XF\AddOn\StepRunnerUpgradeTrait;

class Setup extends AbstractSetup
{
	use StepRunnerInstallTrait;
	use StepRunnerUpgradeTrait;
	use StepRunnerUninstallTrait;

	public const PROVIDER_ID = 'gavosumup';

	public function installStep1()
	{
		$this->db()->insert('xf_payment_provider', [
			'provider_id' => self::PROVIDER_ID,
			'provider_class' => 'Gavo\SumUp:SumUp',
			'addon_id' => 'Gavo/SumUp',
		], false, 'provider_class = VALUES(provider_class), addon_id = VALUES(addon_id)');
	}

	public function uninstallStep1()
	{
		// Payment profiles using SumUp stop working once the provider is gone, so they're removed too (purchase logs are kept).
		$this->db()->delete('xf_payment_profile', 'provider_id = ?', self::PROVIDER_ID);
		$this->db()->delete('xf_payment_provider', 'provider_id = ?', self::PROVIDER_ID);
	}
}
