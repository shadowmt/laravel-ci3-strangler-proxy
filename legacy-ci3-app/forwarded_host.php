<?php
/**
 * Trust the front's X-Forwarded-Host for $_SERVER['HTTP_HOST'].
 *
 * This container is reachable only from the Laravel front: it publishes no host port and lives on the
 * internal ci3-internal network, so the address Apache sees is the container's own private one. Any
 * legacy code that builds an absolute URL from HTTP_HOST -- and CodeIgniter's own base_url()
 * auto-detection -- would otherwise hand the browser an unroutable address.
 *
 * This file is require()d from index.php BEFORE system/core/CodeIgniter.php, which is the only window
 * in which the framework has not already read these keys.
 *
 * Scope: this fixes host naming only. It is not the authorization boundary -- that is the HMAC over
 * the X-Proxy-* headers, verified in Proxy_auth. A spoofed X-Forwarded-Host could at worst alter the
 * host string echoed into generated URLs, and the character class below keeps that value inert.
 */
// Trust assumption: accepted because this container publishes no port and its only peer is the front, which sets it from PROXY_PUBLIC_HOST, never from the client's Host.
if (isset($_SERVER['HTTP_X_FORWARDED_HOST']) && $_SERVER['HTTP_X_FORWARDED_HOST'] !== '')
{
	// A proxy chain puts the client-facing host first; this PoC's chain is one hop.
	$forwarded_host = trim(explode(',', $_SERVER['HTTP_X_FORWARDED_HOST'])[0]);

	if ($forwarded_host !== '' && preg_match('/^[A-Za-z0-9.\-:]+$/', $forwarded_host) === 1)
	{
		$_SERVER['HTTP_HOST'] = $forwarded_host;
	}

	unset($forwarded_host);
}
