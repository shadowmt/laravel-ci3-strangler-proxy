<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * MY_Controller -- the protection marker of this PoC.
 *
 * Proxy_auth::sync() decides whether a request needs the front's assertion by asking
 * "does this controller extend MY_Controller?". That single line is both the mechanism and the
 * hazard: it is what makes protection opt-in per screen, so any controller left extending
 * CI_Controller is served without any header being required. The stock Welcome controller is left
 * that way deliberately, and the Makefile smoke target proves it (200 on /legacy/ with no session
 * and no headers). A real migration moves screens under this base class one at a time and has to
 * find every one that was missed.
 */
class MY_Controller extends CI_Controller
{
	/**
	 * Constructor deliberately does NOT load the session library.
	 *
	 * The session is started by Proxy_auth::sync() in the post_controller_constructor hook, which
	 * runs after this constructor. If the session were started here, PHP would first restore the
	 * session identified by the incoming ci_session cookie -- exactly the state the projection
	 * pattern is built to ignore -- and the rebuild would no longer be from scratch.
	 */
	public function __construct()
	{
		parent::__construct();
	}

	/**
	 * A named accessor for the projected identity.
	 *
	 * It reads nothing but the CI3 session API, which is the point: $this->session->userdata() kept
	 * working unchanged for legacy screens even though the thing behind it is now rebuilt from a
	 * signed header set on every request.
	 */
	protected function identity()
	{
		return array(
			'user_id' => $this->session->userdata('user_id'),
			'username' => $this->session->userdata('username'),
			'role' => $this->session->userdata('role')
		);
	}
}
