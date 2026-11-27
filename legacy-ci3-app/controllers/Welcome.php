<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Stock CodeIgniter 3 front page, left exactly as shipped -- and deliberately public.
 *
 * This is the PoC's HOOK BYPASS HAZARD, kept visible on purpose. Proxy_auth::sync() only rebuilds a
 * session for controllers that extend MY_Controller; this one extends CI_Controller, so the
 * post_controller_constructor hook returns immediately and the page is served with no X-Proxy-*
 * headers, no signature and no front session at all. That is fine for a landing page and dangerous
 * for anything that shows user data, and the difference is invisible from the outside -- which is
 * why "the front is the only thing that can reach me" is not a substitute for per-screen protection.
 *
 * Smoke note: `make smoke` (check 3) asserts this stays reachable at /legacy/ with an empty cookie jar
 * (200 + "Welcome to CodeIgniter"), so the gap is stated by the test suite rather than assumed away.
 */
class Welcome extends CI_Controller {

	/**
	 * Index Page for this controller.
	 *
	 * Maps to the following URL
	 * 		http://example.com/index.php/welcome
	 *	- or -
	 * 		http://example.com/index.php/welcome/index
	 *	- or -
	 * Since this controller is set as the default controller in
	 * config/routes.php, it's displayed at http://example.com/
	 * @see https://codeigniter.com/userguide3/general/urls.html
	 */
	public function index()
	{
		$this->load->view('welcome_message');
	}
}
