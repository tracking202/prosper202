<?php
declare(strict_types=1);

//write out a transparent 1x1 gif
header("content-type: image/gif"); 
header('Content-Length: 43');
header('Cache-Control: no-cache, no-store, max-age=0, must-revalidate');
header('Expires: Sun, 03 Feb 2008 05:00:00 GMT'); // Date in the past
header("Pragma: no-cache");
header('P3P: CP="Prosper202 does not have a P3P policy"');
echo base64_decode("R0lGODlhAQABAIAAAAAAAAAAACH5BAEAAAAALAAAAAABAAEAAAICRAEAOw==");

include_once(substr(__DIR__, 0,-19) . '/202-config/connect2.php');
include_once(substr(__DIR__, 0,-19) . '/202-config/class-dataengine-slim.php');
include_once(substr(__DIR__, 0,-19) . '/202-config/static-endpoint-helpers.php');
// Global Privacy Control is the visitor's refusal, as p202_consent=0 is:
// every reader below, the inbound log and its replay included, reads it so.
$_GET = \Prosper202\Identity\RequestSignals::withGlobalPrivacyControl($_GET, $_SERVER);
p202InboundLogWatch($db, 'gpx');

//get the aff_camapaign_id
$mysql['click_id'] = 0;
$mysql['cid'] = 0;
$mysql['use_pixel_payout'] = 0;

//grab the cid (the campaign whose own cookie names the click)
$campaignIdFromRequest = p202ParseClickId($_GET['cid'] ?? null) ?? 0;
$mysql['cid'] = (string) $campaignIdFromRequest;

// The click: the subid parameter, the campaign's cookie, the general cookie
// (p202ClickIdFromRequest). A value that is present and not an exact click
// id is refused rather than cast ("123.9" is not click 123) and rather than
// falling back to the IP lookup below.
$requestedClick = p202ClickIdFromRequest($_GET, $_COOKIE, $campaignIdFromRequest);
if ($requestedClick['malformed'] !== null) {
    error_log('gpx: refusing malformed ' . $requestedClick['malformed'] . ' click id');
    \Prosper202\InboundLog\RequestLog::current()?->refuse('malformed_click', 'The ' . $requestedClick['malformed'] . ' does not hold a click id.');
    exit;
}
// A signed PurLink SubID names its click once its MAC verifies, and records
// on its offer (as on gpb.php); one that does not verify records nothing.
try {
    $purLink = p202PurLinkFromRequest($db, $requestedClick, 'gpx');
} catch (\RuntimeException $purLinkError) {
    // The image is already sent; the log is the only place to say so.
    error_log($purLinkError->getMessage());
    exit;
}
if ($purLink === false) {
    exit;
}
$purLinkSubid = $purLink === null ? null : $requestedClick['purlink'];
$purLinkKey = $purLink['key'] ?? null;
// How the click was found, kept on the conversion (MatchMethod): the
// parameter or the cookie that named it, or the address it was guessed from.
$matchedBy = $requestedClick['method'] ?? \Prosper202\Conversion\Ledger\MatchMethod::SAME_IP;
// The accounts a click found by a parameter an account lists may belong to; null for any.
$adClickOwners = null;
// Neither the SubID nor a cookie named a click: the one click carrying an ad
// click id the request sends, as gpb.php finds it (p202PixelClickByAdClickId()).
$adClick = $requestedClick['click_id'] === null ? p202PixelClickByAdClickId($db, $_GET, 'gpx') : null;
if ($requestedClick['click_id'] !== null) {
    $mysql['click_id'] = (string) $requestedClick['click_id'];
} elseif ($adClick !== null) {
    $mysql['click_id'] = (string) $adClick['click_id'];
    $adClickOwners = $adClick['owners'];
    $matchedBy = \Prosper202\Conversion\Ledger\MatchMethod::AD_CLICK_ID;
} else {
            // Nothing named a click: in the account whose pixel this is
            // (pixelAccount()), the latest click of the visitor the p202vid
            // cookie belongs to (p202VisitorCookieClick()), else the latest
            // from this address, when that account has the fallback on
            // (p202SameIpFallbackClick()): of the campaign the pixel names,
            // when it names one. Both are inferred, and both only for a
            // visitor who may be recognised.
            $pixelAccount = \Prosper202\Conversion\SameIpFallback::pixelAccount(
                new \Prosper202\Database\Connection($db),
                $_GET['cid'] ?? null,
                'gpx'
            );
            $pixelCampaign = \Prosper202\Click\ClickId::parse($_GET['cid'] ?? null);
            if ($pixelAccount !== null) {
                p202ApplyOwnerPrivacy($pixelAccount['user_id']);
            }
            if (!\Prosper202\Identity\RequestSignals::consentGiven($_GET)) {
                // A visitor who refused: no click is looked for, and the sale is only counted.
                p202CountRefusedSale(
                    $db,
                    'gpx',
                    $pixelAccount,
                    $pixelCampaign,
                    $_GET,
                    \Prosper202\Conversion\SentAmount::of($_GET['amount'] ?? null),
                    \Prosper202\Conversion\Ledger\ConversionSource::PIXEL
                );
                return;
            }
            $visitorClick = p202VisitorCookieClick($db, $pixelAccount, $_GET, $_COOKIE, $pixelCampaign);
            $click_row1 = $visitorClick === null ? p202SameIpFallbackClick($db, $pixelAccount, $_GET, $pixelCampaign) : null;

            if ($visitorClick !== null) {
                $mysql['click_id'] = (string) $visitorClick;
                $matchedBy = \Prosper202\Conversion\Ledger\MatchMethod::VISITOR_COOKIE;
            } elseif ($click_row1 !== null) {
                $mysql['click_id'] = (string) $click_row1['click_id'];
                $mysql['ppc_account_id'] = (string) $click_row1['ppc_account_id'];
            }
}

if (is_numeric($mysql['click_id'])) {

    if ((int) $mysql['click_id'] <= 0) {
        \Prosper202\InboundLog\RequestLog::current()?->refuse('no_click', 'Nothing named a click, and neither the visitor cookie nor the same-IP fallback found one.');
        return; // nothing named a click, and none from this address
    }
    // The click's latest visit, which the conversion credits (p202PixelClickSql()).
    $cpa_sql = p202PixelClickSql((int) $mysql['click_id']);
    $cpa_result = $db->query($cpa_sql);
    if ($cpa_result === false) {
        record_mysql_error($db, $cpa_sql);
    }
    $cpa_row = p202FetchRow($cpa_result, $cpa_sql);
    // A click found by a parameter an account lists is that account's (as on gpb.php).
    $notTheListingAccounts = $cpa_row && $adClickOwners !== null
        && !in_array((int) $cpa_row['user_id'], $adClickOwners, true);
    if (!$cpa_row || $notTheListingAccounts) {
		// Unknown click id; nothing to convert.
		\Prosper202\InboundLog\RequestLog::current()?->click((int) $mysql['click_id']);
		\Prosper202\InboundLog\RequestLog::current()?->legacyResult('unknown_click');
		return;
	}
	// The click's account owns this request's log row, the event path's included.
	\Prosper202\InboundLog\RequestLog::current()?->account($cpa_row['user_id'] ?? null);
	\Prosper202\InboundLog\RequestLog::current()?->click((int) $mysql['click_id']);
	if ($purLinkSubid === null) {
		// Kept with how it was found, so a refused request can be recorded from the log.
		\Prosper202\InboundLog\RequestLog::current()?->matched((int) $mysql['click_id'], $matchedBy);
	}

	// Postback authentication: the click's account's token or signature,
	// before anything is written. The image went out first, so a refusal is logged.
	if (p202PostbackAuthRefusal($db, $cpa_row['user_id'] ?? null, 'gpx') !== null) {
		return;
	}

	// The privacy setting of the click's account, and what the browser's consent
	// cookies answer, before the event, the gate below and the conversion read them.
	p202ApplyOwnerPrivacy($cpa_row['user_id'] ?? null);
	if ($matchedBy === \Prosper202\Conversion\Ledger\MatchMethod::COOKIE && !\Prosper202\Identity\RequestSignals::consentGiven($_GET)) {
		// Only a cookie names the click, and the visitor refuses: the click keeps the refusal, and the sale is only counted.
		\Prosper202\Identity\ConsentRefusal::recordOnItsOwn(new \Prosper202\Database\Connection($db), (int) $mysql['click_id'], (int) $cpa_row['user_id'], time());
		p202CountRefusedSale(
			$db,
			'gpx',
			\Prosper202\Conversion\SameIpFallback::pixelAccount(new \Prosper202\Database\Connection($db), $_GET['cid'] ?? null, 'gpx'),
			\Prosper202\Click\ClickId::parse($_GET['cid'] ?? null),
			$_GET,
			\Prosper202\Conversion\SentAmount::of($_GET['amount'] ?? null),
			\Prosper202\Conversion\Ledger\ConversionSource::PIXEL
		);
		return;
	}

	// An event (plan §2.2): stored on the click and evaluated by its goals.
	// The image has already been sent, so a refusal is logged. The event
	// id dedupes a reload, so the one-conversion-per-click gate below is
	// for plain conversions only; a campaign without goals takes that path
	// as it always has, with the event's name kept on the row.
	$eventName = null;
	try {
		$webEvent = $purLinkSubid !== null
			? p202RecordPurLinkWebEvent($db, $purLinkSubid, (string) $purLinkKey, $_GET, \Prosper202\Conversion\Ledger\ConfirmedBy::NOTHING)
			: p202RecordWebEvent($db, (int) $mysql['click_id'], $_GET, $matchedBy, ['browser' => false, 'confirmed_by' => \Prosper202\Conversion\Ledger\ConfirmedBy::NOTHING]);
	} catch (\Throwable $webEventError) {
		error_log('gpx: event recording failed for click ' . $mysql['click_id'] . ': ' . $webEventError->getMessage());
		\Prosper202\InboundLog\RequestLog::current()?->refuse('failed', 'The event could not be recorded just now.');
		return;
	}
	if ($webEvent !== null && $webEvent['status'] !== 'no_goals') {
		if ($webEvent['status'] !== 'recorded') {
			error_log('gpx: event refused for click ' . $mysql['click_id'] . ' (' . $webEvent['status'] . '): '
				. ($webEvent['message'] ?? $webEvent['reason'] ?? ''));
			\Prosper202\InboundLog\RequestLog::current()?->refuse('event_' . $webEvent['status'], (string) ($webEvent['message'] ?? $webEvent['reason'] ?? ''));
		} else {
			\Prosper202\InboundLog\RequestLog::current()?->converted('event_recorded', null, null, 'The event was recorded.');
		}
		return;
	}
	$eventName = $webEvent['event_name'] ?? null;

        // Record when the click has not converted yet, OR when the pixel
        // carries a transaction id: a distinct txid is a repeat purchase from
        // the same click (LTV), while a replayed txid is safely de-duplicated
        // by p202RecordConversion. Without a txid a retry cannot be told apart
        // from a repeat, so the legacy one-conversion-per-click gate stands.
        // A pixel that refuses consent goes on to the writer too: it stores the
        // click's refusal under its lock, then applies the same gate.
        if (
            !$cpa_row['click_lead'] || p202ExtractTransactionId($_GET) !== ''
            || !\Prosper202\Identity\RequestSignals::consentGiven($_GET)
        ) {

                $mysql['campaign_id'] = $db->real_escape_string((string) ($cpa_row['aff_campaign_id'] ?? ''));
                $mysql['click_user_id'] = $db->real_escape_string((string) ($cpa_row['user_id'] ?? ''));
                $mysql['click_time'] = $db->real_escape_string((string) ($cpa_row['click_time'] ?? '0'));

		$conv_time = time();
		$mysql['conv_time'] = $conv_time;

		$mysql['click_cpa'] = $db->real_escape_string((string) ($cpa_row['click_cpa'] ?? ''));

			$sentAmount = \Prosper202\Conversion\SentAmount::of($_GET['amount'] ?? null);
			if ($sentAmount->refusal !== null) {
				// The image has already been sent; the inbound log says why nothing was recorded.
				p202RefuseAmount($db, (int) $mysql['click_id'], (int) $cpa_row['user_id'], $_GET, $sentAmount->refusal);
				return;
			}
			if ($sentAmount->value !== null) {
				$mysql['use_pixel_payout'] = 1;
				$mysql['click_payout'] = $sentAmount->value;
			}

		// The pixel's amount, when it names one. Without one p202RecordConversion()
		// reads no payout from here: the writer applies the campaign's default.
		$click_payout_for_log = ($mysql['use_pixel_payout'] == 1) ? (string) $sentAmount->value : '0';

		// Atomic + idempotent: locks the click, dedupes on transaction id, and
		// applies the click update and conversion_logs insert in one transaction.
		$conversionResult = ['conv_id' => 0, 'duplicate' => false];
        \Prosper202\InboundLog\RequestLog::current()?->account($cpa_row['user_id'] ?? null);
		try {
		$conversionResult = p202RecordConversion(
			$db,
			[
				'click_id'        => (int) $mysql['click_id'],
				'user_id'         => (string) ($cpa_row['user_id'] ?? '0'),
				'conv_time'       => $conv_time,
				'ip'              => p202StoredVisitorIp(),
				'pixel_type'      => 1,
				'user_agent'      => p202StoredUserAgent(),
				'click_payout'    => $click_payout_for_log,
				'event_name'      => $eventName,
				// The click_lead read above is a fast path; the writer re-checks
				// it under the click lock so two concurrent id-less pixels
				// record one conversion, not two.
				'once_per_click'  => p202ExtractTransactionId($_GET) === '',
                // A refusing pixel passed the click_lead fast path above; the writer applies it under the lock.
                'once_per_click_strict' => p202ExtractTransactionId($_GET) === ''
                    && !\Prosper202\Identity\RequestSignals::consentGiven($_GET),
                // The traffic source's server postbacks, queued with the row and sent below (as gpb.php).
                'notify_traffic_source' => true,
                // A refusal on this request: no destination is sent it.
                'consent_withheld' => !\Prosper202\Identity\RequestSignals::consentGiven($_GET),
                // A browser pixel proves nothing: its token is in the page.
                'confirmed_by' => \Prosper202\Conversion\Ledger\ConfirmedBy::NOTHING,
			],
			$matchedBy,
			(string) ($cpa_row['click_cpa'] ?? ''),
			$mysql['use_pixel_payout'] == 1,
			($mysql['use_pixel_payout'] == 1) ? (string) $sentAmount->value : '',
			p202ExtractTransactionId($_GET),
			p202ExtractCustomer($_GET),
			p202ExtractItems($_GET),
			$purLinkSubid,
			$purLinkKey,
		);
		} catch (\Prosper202\Conversion\Ledger\AmountOutOfRange $amountError) {
			// The pixel answers its image either way; the inbound log says why nothing was recorded (Y5N2).
			\Prosper202\InboundLog\RequestLog::current()?->refuse('amount_out_of_range', $amountError->getMessage(), 422);
		} catch (\Throwable $conversionError) {
			error_log('gpx: conversion recording failed for click ' . $mysql['click_id'] . ': ' . $conversionError->getMessage());
			\Prosper202\InboundLog\RequestLog::current()?->refuse('failed', 'The conversion could not be recorded just now.');
		}
		$conversionId = $conversionResult['conv_id'];
		if ($conversionId > 0) {
			p202LinkConversionIdentity($db, (int) $mysql['click_id'], $_GET);
		}

	} else {
		\Prosper202\InboundLog\RequestLog::current()?->account($cpa_row['user_id'] ?? null);
		\Prosper202\InboundLog\RequestLog::current()?->click((int) $mysql['click_id']);
		\Prosper202\InboundLog\RequestLog::current()?->legacyResult('already_lead');
	}
}

// The queued server postbacks, once the answer has gone (or by the worker).
p202SendQueuedPostbacksAfterAnswer($db, (int) ($conversionId ?? 0));
