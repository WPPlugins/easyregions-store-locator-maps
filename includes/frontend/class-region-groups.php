<?php
/**
 * Groups of countries a map can start at: the continents and the European
 * Union. A group has a map of its own ( data/.../group-<group>.json ) and the
 * map stays inside it the way a map that starts at a country does.
 *
 * @author Tijmen Smit
 * @since  1.0.0
 */

namespace WPSL\Region_Maps\Frontend;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Region_Groups {

    /**
     * ISO 3166-1 alpha-2 country codes belonging to each regional group.
     *
     * @since 1.0.0
     * @var   array
     */
    const COUNTRIES = [
        'eu'            => [ 'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK' ],
        'europe'        => [ 'AD', 'AL', 'AM', 'AT', 'AX', 'AZ', 'BA', 'BE', 'BG', 'BY', 'CH', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FO', 'FR', 'GB', 'GE', 'GG', 'GR', 'HR', 'HU', 'IE', 'IM', 'IS', 'IT', 'JE', 'KZ', 'LI', 'LT', 'LU', 'LV', 'MC', 'MD', 'ME', 'MK', 'MT', 'NL', 'NO', 'PL', 'PT', 'RO', 'RS', 'RU', 'SE', 'SI', 'SK', 'SM', 'TR', 'UA', 'VA', 'XK' ],
        'africa'        => [ 'AO', 'BF', 'BI', 'BJ', 'BW', 'CD', 'CF', 'CG', 'CI', 'CM', 'CV', 'DJ', 'DZ', 'EG', 'EH', 'ER', 'ET', 'GA', 'GH', 'GM', 'GN', 'GQ', 'GW', 'KE', 'KM', 'LR', 'LS', 'LY', 'MA', 'MG', 'ML', 'MR', 'MU', 'MW', 'MZ', 'NA', 'NE', 'NG', 'RW', 'SC', 'SD', 'SH', 'SL', 'SN', 'SO', 'SS', 'ST', 'SZ', 'TD', 'TG', 'TN', 'TZ', 'UG', 'ZA', 'ZM', 'ZW' ],
        'asia'          => [ 'AE', 'AF', 'AM', 'AZ', 'BD', 'BH', 'BN', 'BT', 'CN', 'CY', 'EG', 'GE', 'HK', 'ID', 'IL', 'IN', 'IQ', 'IR', 'JO', 'JP', 'KG', 'KH', 'KP', 'KR', 'KW', 'KZ', 'LA', 'LB', 'LK', 'MM', 'MN', 'MO', 'MV', 'MY', 'NP', 'OM', 'PH', 'PK', 'PS', 'QA', 'RU', 'SA', 'SG', 'SY', 'TH', 'TJ', 'TL', 'TM', 'TR', 'TW', 'UZ', 'VN', 'YE' ],
        'north-america' => [ 'AG', 'AI', 'AW', 'BB', 'BL', 'BM', 'BS', 'BZ', 'CA', 'CR', 'CU', 'CW', 'DM', 'DO', 'GD', 'GL', 'GT', 'HN', 'HT', 'JM', 'KN', 'KY', 'LC', 'MF', 'MS', 'MX', 'NI', 'PA', 'PM', 'PR', 'SV', 'SX', 'TC', 'TT', 'US', 'VC', 'VG', 'VI' ],
        'south-america' => [ 'AR', 'BO', 'BR', 'CL', 'CO', 'EC', 'FK', 'GS', 'GY', 'PE', 'PY', 'SR', 'UY', 'VE' ],
        'oceania'       => [ 'AS', 'AU', 'CK', 'FJ', 'FM', 'GU', 'ID', 'KI', 'MH', 'MP', 'NC', 'NF', 'NR', 'NU', 'NZ', 'PF', 'PG', 'PN', 'PW', 'SB', 'TO', 'TV', 'VU', 'WF', 'WS' ],
    ];

    /**
     * Whether a value is a group.
     *
     * @since  1.0.0
     * @param  string $key The value.
     * @return bool
     */
    public static function is_group( $key ) {
        return is_string( $key ) && isset( self::COUNTRIES[ $key ] );
    }

    /**
     * The name of a group.
     *
     * @since  1.0.0
     * @param  string $key A group.
     * @return string
     */
    public static function name( $key ) {
        $names = [
            'eu'            => __( 'European Union', 'easyregions-store-locator-maps' ),
            'europe'        => __( 'Europe', 'easyregions-store-locator-maps' ),
            'africa'        => __( 'Africa', 'easyregions-store-locator-maps' ),
            'asia'          => __( 'Asia', 'easyregions-store-locator-maps' ),
            'north-america' => __( 'North America', 'easyregions-store-locator-maps' ),
            'south-america' => __( 'South America', 'easyregions-store-locator-maps' ),
            'oceania'       => __( 'Oceania', 'easyregions-store-locator-maps' ),
        ];

        return isset( $names[ $key ] ) ? $names[ $key ] : $key;
    }

    /**
     * The countries of a group.
     *
     * @since  1.0.0
     * @param  string $key A group.
     * @return string[]
     */
    public static function countries( $key ) {
        return self::is_group( $key ) ? self::COUNTRIES[ $key ] : [];
    }
}