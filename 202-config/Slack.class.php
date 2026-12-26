<?php
declare(strict_types=1);

use Prosper202\Notifications\SlackWebhook;

/**
 * An account's notices of what was done, sent to its Slack webhook, its
 * Telegram chat, or both.
 */
class Slack {

    /**
     * @param string|null $webhook_url null when the account has no Slack webhook
     * @param \Prosper202\Notifications\SlackNoticeQueue|null $queue where push()
     *        queues the notice for $accountId; null sends it at once, in this request
     * @param \Prosper202\Notifications\TelegramNoticeQueue|null $telegram null when it has no Telegram bot
     */
    public function __construct(
        private $webhook_url,
        private ?SlackWebhook $webhook = null,
        private ?\Prosper202\Notifications\SlackNoticeQueue $queue = null,
        private int $accountId = 0,
        private ?\Prosper202\Database\Connection $conn = null,
        private ?\Prosper202\Notifications\TelegramNoticeQueue $telegram = null
    ) {
    }

    /**
     * A notifier for the account's own saved webhook (SlackWebhook::ofAccount())
     * and Telegram bot, or null when it has neither. One that could not be read
     * is logged and left out. Its notices are queued (NoticeQueue) and sent by
     * the cron job, or by this request once its answer has gone.
     */
    public static function forAccount(\mysqli $db, int $accountId): ?self
    {
        $conn = new \Prosper202\Database\Connection($db);
        $url = null;
        $telegram = false;
        try {
            $url = SlackWebhook::ofAccount($conn, $accountId);
        } catch (\Throwable $e) {
            error_log('Slack: the webhook of account ' . $accountId . ' could not be read: ' . $e->getMessage());
        }
        try {
            $telegram = \Prosper202\Notifications\TelegramBot::isSetFor($conn, $accountId);
        } catch (\Throwable $e) {
            error_log('Telegram: the bot of account ' . $accountId . ' could not be read: ' . $e->getMessage());
        }

        return $url === null && !$telegram ? null : new self(
            $url,
            null,
            new \Prosper202\Notifications\SlackNoticeQueue($conn),
            $accountId,
            $conn,
            $telegram ? new \Prosper202\Notifications\TelegramNoticeQueue($conn) : null
        );
    }

    /**
     * Queue a notice, or with no queue send it: true when it was queued or
     * taken everywhere it goes. One that was not is logged here with why,
     * and answers false, so the action that sent it goes on and answers for
     * itself. A notice the queue cannot take (no table of it until the
     * upgrade has run) is sent at once instead. It throws only a lock error
     * inside the caller's transaction, which that error may have ended.
     */
    public function push($placeholder, $vars = []): bool
    {
        $placeholder = (string) $placeholder;
        $message = $this->getMessage($placeholder, $vars);
        if ($message === '') {
            error_log('Slack: the "' . $placeholder . '" notice was not sent: no message is defined for it');
            return false;
        }
        $slack = $this->webhook_url === null
            || $this->taken(
                $this->queue,
                $placeholder,
                $this->payload($message),
                fn (string $body): ?string => $this->sendNow($body)
            );
        $telegram = $this->telegram;

        return ($telegram === null || $this->taken(
            $telegram,
            $placeholder,
            \Prosper202\Notifications\TelegramBot::text($message, self::knownSender()),
            fn (string $body): ?string => $telegram->sendNow($this->accountId, $body)
        )) && $slack;
    }

    /**
     * Whether one service took the notice; why not is logged.
     *
     * @param \Closure(string): ?string $sendNow null when it was taken, else why not
     */
    private function taken(
        ?\Prosper202\Notifications\NoticeQueue $queue,
        string $placeholder,
        string $body,
        \Closure $sendNow
    ): bool
    {
        $service = $queue === null ? 'Slack' : $queue::SERVICE;
        if ($queue !== null) {
            try {
                $id = $queue->queue($this->accountId, $placeholder, $body);
                if ($this->conn !== null) {
                    $queue::afterAnswer($this->conn, $id);
                }

                return true;
            } catch (\Throwable $e) {
                if (
                    $this->conn?->inTransaction() === true
                    && \Prosper202\Database\Connection::isRetryableLockError($e)
                ) {
                    throw $e;
                }
                error_log($service . ': the "' . $placeholder . '" notice could not be queued, so it is sent now: '
                    . $e->getMessage());
            }
        }
        $why = $sendNow($body);
        if ($why !== null) {
            error_log($service . ': the "' . $placeholder . '" notice was not sent: ' . $why);
        }

        return $why === null;
    }

  private function getMessage($placeholder, $vars = []) {
  	static $messages = [
  		
  		//Traffic Source
  		'traffic_source_created' => 'Traffice Source: [name] Created by #[user]',
  		'traffic_source_deleted' => 'Traffice Source: [name] Deleted by #[user]',
  		'traffic_source_name_changed' => 'Traffice Source Name changed from: [old_name] to: [new_name] by #[user]',

  		//Traffic Source Account
  		'traffic_source_account_created' => 'Traffice Source Account: [account_name] added to: [network_name] by #[user]',
  		'traffic_source_account_deleted' => 'Traffice Source Account: [account_name] Deleted by #[user]',
  		'traffic_source_account_name_changed' => 'Traffice Source: [network_name] Account Name changed from: [old_account_name] to: [new_account_name] by #[user]',
  		'traffic_source_account_pixel_added' => '[type] Pixel Code added to Traffic Source: [network_name] Account: [account_name] by #[user]',
  		'traffic_source_account_pixel_code_changed' => 'Traffic Source: [network_name] Account: [account_name] Pixel Code changed by #[user]',
  		'traffic_source_account_pixel_type_changed' => 'Traffic Source: [network_name] Account: [account_name] Pixel Type changed from: [old_pixel_type] to: [new_pixel_type] by #[user]',
  		
  		//Campaign Category
  		'campaign_category_created' => 'Campaign Category: [name] Created by #[user]',
  		'campaign_category_deleted' => 'Campaign Category: [name] Deleted by #[user]',
  		'campaign_category_name_changed' => 'Campaign Category Name changed from: [old_name] to: [new_name] by #[user]',

  		//Campaign
  		'campaign_created' => 'Campaign: [name] Created by #[user]',
  		'campaign_name_changed' => 'Campaign Name changed from: [old_name] to: [new_name] by #[user]',
  		'campaign_category_changed' => 'Campaign: [name] Category changed from [old_category] to: [new_category] by #[user]',
  		'campaign_category_rotation_changed' => 'Campaign: [name] Rotations turned [status] by #[user]',
  		'campaign_url_changed' => 'Campaign: [name] URL changed from: [old_url] to: [new_url] by #[user]',
  		'campaign_payout_changed' => 'Campaign: [name] Payout changed from: $[old_payout] to: $[new_payout] by #[user]',
  		'campaign_cloaking_changed' => 'Campaign: [name] Cloaking turned [status] by #[user]',

  		//Simple Landing Page
  		'simple_landing_page_created' => 'Simple Landing Page: [name] Created by #[user]',
  		'simple_landing_page_deleted' => 'Simple Landing Page: [name] Deleted by #[user]',
  		'simple_landing_page_campaign_changed' => 'Simple Landing Page: [name] Campaign changed from: [old_campaign] to: [new_campaign] by #[user]',
  		'simple_landing_page_name_changed' => 'Simple Landing Page Nickname changed from: [old_name] to: [new_name] by #[user]',
  		'simple_landing_page_url_changed' => 'Simple Landing Page: [name] URL changed from: [old_url] to: [new_url] by #[user]',

  		//Advanced Landing Page
  		'advanced_landing_page_created' => 'Advanced Landing Page: [name] Created by #[user]',
  		'advanced_landing_page_deleted' => 'Advanced Landing Page: [name] Deleted by #[user]',
  		'advanced_landing_page_name_changed' => 'Advanced Landing Page Nickname changed from: [old_name] to: [new_name] by #[user]',
  		'advanced_landing_page_url_changed' => 'Advanced Landing Page: [name] URL changed from: [old_url] to: [new_url] by #[user]',

  		//Text Ad
  		'ad_copy_created' => 'Ad Copy: [name] Created by #[user]',
  		'ad_copy_deleted' => 'Ad Copy: [name] Deleted by #[user]',
  		'ad_copy_campaign_changed' => 'Ad Copy: [name] Campaign changed from: [old_campaign] to: [new_campaign] by #[user]',
  		'ad_copy_landing_page_changed' => 'Ad Copy: [name] Landing Page changed from: [old_lp] to: [new_lp] by #[user]',
  		'ad_copy_name_changed' => 'Ad Copy Name changed from: [old_name] to: [new_name] by #[user]',
  		'ad_copy_headline_changed' => 'Ad Copy: [name] Headline changed from: [old_headline] to: [new_headline] by #[user]',
  		'ad_copy_description_changed' => 'Ad Copy: [name] Description changed from: [old_description] to: [new_description] by #[user]',
  		'ad_copy_display_url_changed' => 'Ad Copy: [name] Display URL changed from: [old_url] to: [new_url] by #[user]',

  		//Smart Rotator
  		'rotator_created' => 'Smart Redirector: [name] Created by #[user]',
  		'rotator_deleted' => 'Smart Redirector: [name] Deleted by #[user]',

  		//Smart Redirector Defaults
  		'rotator_defaults_added' => 'Smart Redirector: [name] Defaults set to: [default_type] - [default_value] by #[user]',
  		'rotator_defaults_added_to_monetizer' => 'Smart Redirector: [name] Defaults set to: Auto Monetizer by #[user]',
  		'rotator_defaults_changed' => 'Smart Redirector: [name] Defaults changed from: [default_from_type] - [default_from_value] to: [default_to_type] - [default_to_value] by #[user]',
  		'rotator_defaults_changed_from_monetizer' => 'Smart Redirector: [name] Defaults changed from: Auto Monetizer to: [default_to_type] - [default_to_value] by #[user]',
  		'rotator_defaults_changed_to_monetizer' => 'Smart Redirector: [name] Defaults changed from: [default_from_type] - [default_from_value] to: Auto Monetizer by #[user]',
  		
  		//Smart Redirector Rule
  		'rotator_rule_created' => 'Smart Redirector: [rotator] Rule: [rule] Added by #[user]',
  		'rotator_rule_deleted' => 'Smart Redirector: [rotator] Rule: [rule] Removed by #[user]',
  		'rotator_rule_name_changed' => 'Smart Redirector: [rotator] Rule Name changed from: [old_name] to: [new_name] by #[user]',
  		'rotator_rule_status_changed' => 'Smart Redirector: [rotator] Rule: [rule] Status changed from: [old_status] to: [new_status] by #[user]',
  		'rotator_rules_criteria_created' => 'Smart Redirector: [rotator] Rule: [rule] Criteria: If [criteria] Added by #[user]',
  		'rotator_rules_criteria_deleted' => 'Smart Redirector: [rotator] Rule: [rule] Criteria: If [criteria] Removed by #[user]',

  		//Smart Redirector Rule Redirect
  		'rotator_redirect_changed' => 'Smart Redirector: [rotator] Rule: [rule] Redirect changed from: [redirect_from_type] - [redirect_from_value] to: [redirect_to_type] - [redirect_to_value] by #[user]',
  		'rotator_redirect_changed_from_monetizer' => 'Smart Redirector: [rotator] Rule: [rule] Redirect changed from: Auto Monetizer to: [redirect_to_type] - [redirect_to_value] by #[user]',
  		'rotator_redirect_changed_to_monetizer' => 'Smart Redirector: [rotator] Rule: [rule] Redirect changed from: [redirect_from_type] - [redirect_from_value] to: Auto Monetizer by #[user]',

      //Simple Landing Page Code Generated
      'simple_landing_page_code_generated' => "Simple Landing Page: [name] Code:\n - Simple Landing Category: [network]\n - Simple Landing Page Campaign: [campaign]\nCreated by #[user]",

      //Advanced Landing Page Code Generated
      'advanced_landing_page_code_generated' => "Advanced Landing Page: [name] Code:\n - Offers Selected:\n [offers]Created by #[user]",

      //Tracking Link
      'tracking_link_created' => '[type] Tracking Link: Id:[id] Created by #[user]',
      'tracking_link_deleted' => '[type] Tracking Link: Id:[id] Deleted by #[user]',

      //Tracking Link Changed
      'tracking_link_category_changed' => '[type] Tracking Link: Id:[id] Category changed from: [old_category] to: [new_category] by #[user]',
      'tracking_link_campaign_changed' => '[type] Tracking Link: Id:[id] Campaign changed from: [old_campaign] to: [new_campaign] by #[user]',
      'tracking_link_method_of_promotion_changed' => '[type] Tracking Link: Id:[id] Method Of Promotion changed from: [old_method] to: [new_method] by #[user]',
  	  'tracking_link_landing_page_changed' => '[type] Tracking Link: Id:[id] Landing Page changed from: [old_lp] to: [new_lp] by #[user]',
      'tracking_link_text_ad_added' => '[type] Tracking Link: Id:[id] Text Ad: [ad] Added by #[user]',
      'tracking_link_text_ad_removed' => '[type] Tracking Link: Id:[id] Text Ad: [ad] Removed by #[user]',
      'tracking_link_text_ad_changed' => '[type] Tracking Link: Id:[id] Text Ad changed from: [old_ad] to: [new_ad] by #[user]',
      'tracking_link_cloaking_changed' => '[type] Tracking Link: Id:[id] Cloaking changed from: [old_type] to: [new_type] by #[user]',
      'tracking_link_pcc_network_changed' => '[type] Tracking Link: Id:[id] Traffic Source changed from: [old_source] to: [new_source] by #[user]',
      'tracking_link_ppc_account_changed' => '[type] Tracking Link: Id:[id] Traffic Source Account changed from: [old_account] to: [new_account] by #[user]',
      'tracking_link_cost_type_changed' => '[type] Tracking Link: Id:[id] Cost Type changed from: [old_type] to: [new_type] by #[user]',
      'tracking_link_cost_value_changed' => '[type] Tracking Link: Id:[id] Cost Value changed from: $[old_value] to: $[new_value] by #[user]',
      'tracking_link_rotator_changed' => '[type] Tracking Link: Id:[id] Rotator changed from: [old_rotator] to: [new_rotator] by #[user]',

      //User Personal Settings
      'user_time_zone_changed' => '#[user] changed the timezone setting from: [old_zone] to: [new_zone]',
      'user_cache_time_changed' => '#[user] changed the cache time setting from: [old_time] to: [new_time]',
      'user_keyword_preference_changed' => '#[user] changed the Keyword Preference setting from: [old_pref] to: [new_pref]',
      'user_referer_changed' => '#[user] changed the Referer Preference setting from: [old_pref] to: [new_pref]',
      'user_pref_cloak_referer_changed' => '#[user] changed the Cloaked Referer setting from: [old_pref] to: [new_pref]',
      'user_email_changed' => '#[user] changed the main account email from: [old_email] to: [new_email]',
      'user_added_app_api_key' => '#[user] created a Prosper202 App API Key',
      'user_removed_app_api_key' => '#[user] removed a Prosper202 App API Key',

      //User Management
      'user_management_user' => '#[user] [type] a Prosper202 ClickServer User: #[username] ([role])',

      //Delete Click Data
      'click_data_deleted' => '#[user] deleted all click data prior to: [date]',

      //MaxMind ISP/Carrier Lookup
      'maxmind_isp_changed' => '#[user] [type] MaxMind ISP/Carrier Lookup',

        //Mobile App Attribution
        'mobile_app_registered' => 'Mobile App: [app] (id [app_id]) Registered by #[user]',

        //Attribution Model
        'attribution_model_created' => 'Attribution Model: [model_name] ([model_type]) Created by #[user]',
        'attribution_model_updated' => 'Attribution Model: [model_name] ([model_type]) Updated by #[user]',
        'attribution_model_deleted' => 'Attribution Model: [model_name] Deleted by #[user]',

      //Failed Login Attempt
      'failed_login' => "Failed Login Attempt:\n - Username: [username]\n - IP Address: [ip]",

    ];

	// An integration's notices are worded in its manifest.
	$message = $messages[$placeholder] ?? \Prosper202\Integrations\Registry::slackNotice((string) $placeholder);
	if ($message === null) {
		return '';
	}

	foreach ($vars as $key => $value) {
		$message = str_replace('[' . $key . ']', SlackWebhook::escape((string)($value ?? '')), $message);
	}

	return $message;
  }

  /** The name a notice goes out under when nothing better is known. */
  public const NEUTRAL_SENDER = 'Prosper202';

  /**
   * Who a notice says it is from (Slack's username), so a channel that hears
   * from several installs can tell them apart: the host the request named.
   * A run with no request — the cron job from the PHP CLI — has no
   * SERVER_NAME (read raw, that was an "Undefined array key" warning on
   * every notice it sent), so it is the install's tracking domain, as
   * getTrackingDomain() falls back to it, and NEUTRAL_SENDER when none is
   * set.
   *
   * @param array<string, mixed> $server normally $_SERVER
   * @param string|null $trackingDomain user 1's user_tracking_domain, as stored; null when it could not be read
   */
  public static function senderName(array $server, ?string $trackingDomain): string
  {
    $name = is_scalar($server['SERVER_NAME'] ?? null) ? trim((string) $server['SERVER_NAME']) : '';
    if ($name !== '') {
      return $name;
    }
    $domain = $trackingDomain === null ? '' : \Prosper202\Click\TrackingDomain::normalize($trackingDomain);

    return $domain !== '' ? $domain : self::NEUTRAL_SENDER;
  }

  /** The sender's name for this request, or '' when nothing better than NEUTRAL_SENDER is known. */
  private static function knownSender(): string
  {
    $name = self::sender();

    return $name === self::NEUTRAL_SENDER ? '' : $name;
  }

  private static function sender(): string
  {
    $hasName = is_scalar($_SERVER['SERVER_NAME'] ?? null) && trim((string) $_SERVER['SERVER_NAME']) !== '';

    return self::senderName($_SERVER, $hasName ? null : self::installTrackingDomain());
  }

  /** The body posted to Slack. */
  public function payload(string $message): string
  {
    return SlackWebhook::body([
            "channel"  		=> "#prosper202",
            "text"      	=> $message,
            "username" 		=> self::sender(),
            "icon_url"    	=> "https://s3-us-west-2.amazonaws.com/slack-files2/avatars/2015-02-28/3879263534_1958d0336574bea6f52d_48.jpg"
    		]);
  }

  /**
   * User 1's tracking domain, as stored; null when there is no database to
   * ask or it could not be read. It only names the sender, so a read that
   * fails costs the notice its install's name, never the notice.
   */
  private static function installTrackingDomain(): ?string
  {
    try {
      if (!class_exists('DB', false)) {
        return null;
      }
      $database = DB::getInstance();
      $mysqli = $database ? $database->getConnection() : null;
      if (!$mysqli instanceof mysqli) {
        return null;
      }
      $conn = new \Prosper202\Database\Connection($mysqli);
      $row = $conn->fetchOne($conn->prepareRead('SELECT user_tracking_domain FROM 202_users_pref WHERE user_id = 1 LIMIT 1'));

      return is_array($row) && is_string($row['user_tracking_domain'] ?? null) ? $row['user_tracking_domain'] : null;
    } catch (\Throwable $e) {
      error_log('Slack: the tracking domain could not be read for the sender name: ' . $e->getMessage());
      return null;
    }
  }

    /** Null when the webhook took it, else why not (SlackWebhook::post()). */
    private function sendNow(string $body): ?string
    {
        $this->webhook ??= new SlackWebhook();

        return $this->webhook->post(is_string($this->webhook_url) ? $this->webhook_url : '', $body);
    }
}
