<?php
/**
 * The address a public signup came from, for rate limiting.
 *
 * REMOTE_ADDR is the only address the connection itself proves. CF-Connecting-IP is a header,
 * so it is read only when REMOTE_ADDR is one of Cloudflare's published ranges
 * (https://www.cloudflare.com/ips/, fetched 2026-11-30); from anywhere else it could be forged.
 */
class Bomb_Bag_Signup_IP {

	const CLOUDFLARE_RANGES = array(
		'173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
		'108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
		'162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
		'2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
		'2a06:98c0::/29', '2c0f:f248::/32',
	);

	public static function resolve() {
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? trim( (string) $_SERVER['REMOTE_ADDR'] ) : '';
		$cf     = isset( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ? trim( (string) $_SERVER['HTTP_CF_CONNECTING_IP'] ) : '';

		$isFromCloudflare = '' !== $cf && filter_var( $cf, FILTER_VALIDATE_IP ) && self::in_ranges( $remote, self::CLOUDFLARE_RANGES );
		if ( $isFromCloudflare ) {
			return $cf;
		}

		return $remote;
	}

	public static function in_ranges( $ip, array $ranges ) {
		$packed = @inet_pton( $ip );
		if ( false === $packed ) {
			return false;
		}

		foreach ( $ranges as $range ) {
			list( $subnet, $bits ) = explode( '/', $range );
			$net = @inet_pton( $subnet );

			$isSameFamily = false !== $net && strlen( $net ) === strlen( $packed );
			if ( ! $isSameFamily ) {
				continue;
			}

			$bits  = (int) $bits;
			$bytes = intdiv( $bits, 8 );
			$rest  = $bits % 8;

			$matches = substr( $packed, 0, $bytes ) === substr( $net, 0, $bytes );
			if ( $matches && $rest ) {
				$mask    = chr( ( 0xff << ( 8 - $rest ) ) & 0xff );
				$matches = ( $packed[ $bytes ] & $mask ) === ( $net[ $bytes ] & $mask );
			}

			if ( $matches ) {
				return true;
			}
		}

		return false;
	}
}
