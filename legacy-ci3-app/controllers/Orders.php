<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * A protected legacy screen.
 *
 * It extends MY_Controller, so Proxy_auth::sync() has already verified the signed assertion and
 * rebuilt the session before index() runs. Nothing in this class mentions the front, the HMAC, or
 * the fact that the session it reads was assembled from headers a millisecond ago -- which is the
 * whole argument for the projection pattern: existing screens do not change.
 */
class Orders extends MY_Controller
{
	public function __construct()
	{
		parent::__construct();

		// base_url() lives in the url helper; loaded here rather than globally so the PoC keeps the
		// default autoload list from P0 untouched.
		$this->load->helper('url');
	}

	public function index()
	{
		$this->load->view('orders', array(
			'identity' => $this->identity(),
			'evidence' => (array) $this->session->userdata('proxy_evidence'),
			'base_url' => base_url()
		));
	}
}
