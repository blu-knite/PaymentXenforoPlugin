<?php
namespace TargetCS\CommunityDonate\Service;

/**
 * Loads and validates the membership catalogue from _data/membership_packages.json.
 * Prices are converted to integer minor units (cents) so no float maths is used.
 * If the file fails validation, the last valid catalogue is used instead.
 */
class Catalogue
{
    const ADDON_ID = 'TargetCS/CommunityDonate';
    const CACHE_KEY = 'membershipCatalogue';
    const FILE = '/_data/membership_packages.json';

    protected $app;
    protected $memo;

    public function __construct(\XF\App $app)
    {
        $this->app = $app;
    }

    /**
     * @return array normalised catalogue: ['currency' => 'USD', 'packages' => [...]]
     * @throws \RuntimeException when there is no valid catalogue at all
     */
    public function get()
    {
        if ($this->memo !== null)
        {
            return $this->memo;
        }

        $file = dirname(__DIR__) . self::FILE;
        $raw = is_readable($file) ? file_get_contents($file) : false;
        $json = $raw !== false ? json_decode($raw, true) : null;

        try
        {
            $catalogue = $this->validate($json);

            // Keep a last-known-good copy, but only write when it actually changed.
            $cached = $this->app->simpleCache()->getValue(self::ADDON_ID, self::CACHE_KEY);
            if (json_encode($cached) !== json_encode($catalogue))
            {
                $this->app->simpleCache()->setValue(self::ADDON_ID, self::CACHE_KEY, $catalogue);
            }

            return $this->memo = $catalogue;
        }
        catch (\RuntimeException $e)
        {
            \XF::logError('TargetCS membership catalogue invalid: ' . $e->getMessage());

            $cached = $this->app->simpleCache()->getValue(self::ADDON_ID, self::CACHE_KEY);
            if (is_array($cached))
            {
                return $this->memo = $cached;
            }

            throw $e;
        }
    }

    /**
     * Returns only enabled packages and plans, for display and purchase.
     */
    public function visible()
    {
        $visible = [];
        foreach ($this->get()['packages'] as $package)
        {
            if (!$package['enabled'])
            {
                continue;
            }

            $plans = array_values(array_filter($package['plans'], function ($plan) {
                return $plan['enabled'];
            }));
            if (!$plans)
            {
                continue;
            }

            $package['plans'] = $plans;
            $visible[] = $package;
        }
        return $visible;
    }

    /**
     * Finds an enabled plan and its package by plan ID. Returns null when invalid.
     */
    public function findPlan($planId)
    {
        foreach ($this->visible() as $package)
        {
            foreach ($package['plans'] as $plan)
            {
                if ($plan['id'] === $planId)
                {
                    return ['package' => $package, 'plan' => $plan];
                }
            }
        }
        return null;
    }

    /**
     * Validates decoded JSON and normalises it. Throws on any problem.
     */
    public function validate($json)
    {
        if (!is_array($json))
        {
            throw new \RuntimeException('Catalogue is missing or not valid JSON.');
        }

        $currency = strtoupper((string)($json['currency'] ?? ''));
        if ($currency !== 'USD')
        {
            throw new \RuntimeException('Catalogue currency must be USD.');
        }

        if (empty($json['packages']) || !is_array($json['packages']))
        {
            throw new \RuntimeException('Catalogue must contain at least one package.');
        }

        $packageIds = [];
        $planIds = [];
        $packages = [];

        foreach ($json['packages'] as $pkg)
        {
            $pid = (string)($pkg['id'] ?? '');
            if (!preg_match('/^[a-z0-9_]{2,40}$/', $pid))
            {
                throw new \RuntimeException("Invalid package id '$pid'.");
            }
            if (isset($packageIds[$pid]))
            {
                throw new \RuntimeException("Duplicate package id '$pid'.");
            }
            $packageIds[$pid] = true;

            $name = trim((string)($pkg['name'] ?? ''));
            if ($name === '' || mb_strlen($name) > 100)
            {
                throw new \RuntimeException("Package '$pid' needs a name of 1 to 100 characters.");
            }

            $plans = [];
            foreach ((array)($pkg['plans'] ?? []) as $plan)
            {
                $plid = (string)($plan['id'] ?? '');
                if (!preg_match('/^[a-z0-9_]{2,40}$/', $plid))
                {
                    throw new \RuntimeException("Invalid plan id '$plid'.");
                }
                if (isset($planIds[$plid]))
                {
                    throw new \RuntimeException("Duplicate plan id '$plid'.");
                }
                $planIds[$plid] = true;

                $planEnabled = !empty($plan['enabled']);
                $duration = $plan['duration_days'] ?? null;
                if ($duration !== null && (!is_int($duration) || $duration < 1 || $duration > 36500))
                {
                    throw new \RuntimeException("Plan '$plid' has an invalid duration.");
                }

                $priceMinor = null;
                if ($planEnabled)
                {
                    $priceMinor = $this->priceToMinor((string)($plan['price'] ?? ''), $plid);
                }

                $plans[] = [
                    'id' => $plid,
                    'name' => trim((string)($plan['name'] ?? $plid)),
                    'duration_days' => $duration,
                    'price_minor' => $priceMinor,
                    'enabled' => $planEnabled
                ];
            }

            $packages[] = [
                'id' => $pid,
                'name' => $name,
                'description' => trim((string)($pkg['description'] ?? '')),
                'enabled' => !empty($pkg['enabled']),
                'plans' => $plans
            ];
        }

        return ['currency' => 'USD', 'packages' => $packages];
    }

    /**
     * Converts a decimal string such as "2.50" into integer cents (250).
     */
    protected function priceToMinor($price, $planId)
    {
        $price = trim($price);
        if (!preg_match('/^\d{1,6}(\.\d{1,2})?$/', $price))
        {
            throw new \RuntimeException("Plan '$planId' has an invalid price.");
        }

        list($whole, $frac) = array_pad(explode('.', $price, 2), 2, '0');
        $minor = ((int)$whole * 100) + (int)str_pad(substr($frac, 0, 2), 2, '0');

        if ($minor < 100)
        {
            throw new \RuntimeException("Plan '$planId' must cost at least 1.00 USD.");
        }
        return $minor;
    }
}
