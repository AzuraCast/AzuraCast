<?php

declare(strict_types=1);

namespace App\Service\IpGeolocator;

use App\Environment;

final class IP2Location extends AbstractIpGeolocator
{
    public static function getReaderShortName(): string
    {
        return 'ip2location';
    }

    public static function getBaseDirectory(): string
    {
        $parentDir = Environment::getInstance()->getParentDirectory();

        $directories = [
            $parentDir . '/ip2location',
            $parentDir . '/storage/ip2location',
            $parentDir . '/storage/geoip',
        ];

        foreach ($directories as $dir) {
            if (is_file($dir . '/IP2LOCATION-LITE-DB11.MMDB')) {
                return $dir;
            }
        }

        return $parentDir . '/storage/geoip';
    }

    public static function getDatabasePath(): string
    {
        return self::getBaseDirectory() . '/IP2LOCATION-LITE-DB11.MMDB';
    }

    public static function getAttribution(): string
    {
        return '<a href="https://www.ip2location.com">'
            . __('AzuraCast uses the IP2Location LITE database for IP geolocation')
            . '</a>';
    }
}
