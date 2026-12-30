<?php
/**
 * WordPress-compatible loader for allowlisted participant JavaScript.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

defined( 'ABSPATH' ) || exit;

Participant_Web_App::render_static_resource();
