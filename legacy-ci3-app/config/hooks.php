<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/*
 * Hook definitions for the auth vertical slice.
 *
 * Path note: CI 3 reads the hook *definitions* from application/config/hooks.php
 * (system/core/Hooks.php loads APPPATH.'config/hooks.php'), and the hook *class file* from the
 * filepath/filename pair below, i.e. application/libraries/Proxy_auth.php. A file at
 * application/hooks.php would never be read.
 *
 * These definitions only take effect once $config['enable_hooks'] is TRUE, which the Dockerfile sed
 * block asserts at build time.
 */

// Makes base_url()/site_url() emit the front's host instead of the back container's private address.
$hook['pre_system'] = array(
	'class' => 'Proxy_auth',
	'function' => 'adopt_base_url',
	'filename' => 'Proxy_auth.php',
	'filepath' => 'libraries'
);

// The projection: rebuild the session from the signed headers before any screen method runs.
$hook['post_controller_constructor'] = array(
	'class' => 'Proxy_auth',
	'function' => 'sync',
	'filename' => 'Proxy_auth.php',
	'filepath' => 'libraries'
);
