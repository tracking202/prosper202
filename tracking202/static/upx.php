<?php
declare(strict_types=1);

header('P3P: CP="Prosper202 does not have a P3P policy"');
include_once(substr(__DIR__, 0,-19) . '/202-config/connect2.php');
include_once(substr(__DIR__, 0,-19) . '/202-config/class-dataengine-slim.php');
include_once(substr(__DIR__, 0,-19) . '/202-config/static-endpoint-helpers.php');
// Global Privacy Control is the visitor's refusal, as p202_consent=0 is:
// every reader below, the inbound log and its replay included, reads it so.
$_GET = \Prosper202\Identity\RequestSignals::withGlobalPrivacyControl($_GET, $_SERVER);
p202InboundLogWatch($db, 'upx');
include_once(substr(__DIR__, 0,-19) . '/202-config/functions-tracking202api.php');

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
    error_log('upx: refusing malformed ' . $requestedClick['malformed'] . ' click id');
    \Prosper202\InboundLog\RequestLog::current()?->refuse('malformed_click', 'The ' . $requestedClick['malformed'] . ' does not hold a click id.');
    exit;
}
// A signed PurLink SubID names its click once its MAC verifies, and records
// on its offer (as on gpb.php); one that does not verify records nothing.
try {
    $purLink = p202PurLinkFromRequest($db, $requestedClick, 'upx');
} catch (\RuntimeException $purLinkError) {
    // Unavailable, not forged: a 5xx so the sender retries.
    error_log($purLinkError->getMessage());
    p202RespondJsonError(503, 'Service unavailable');
}
if ($purLink === false) {
    p202RespondJsonError(404, 'SubID not found');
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
$adClick = $requestedClick['click_id'] === null ? p202PixelClickByAdClickId($db, $_GET, 'upx') : null;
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
                'upx'
            );
            $pixelCampaign = \Prosper202\Click\ClickId::parse($_GET['cid'] ?? null);
            if ($pixelAccount !== null) {
                p202ApplyOwnerPrivacy($pixelAccount['user_id']);
            }
            if (!\Prosper202\Identity\RequestSignals::consentGiven($_GET)) {
                // A visitor who refused: no click is looked for, and the sale is only counted.
                $notCounted = p202CountRefusedSale(
                    $db,
                    'upx',
                    $pixelAccount,
                    $pixelCampaign,
                    $_GET,
                    \Prosper202\Conversion\SentAmount::of($_GET['amount'] ?? null),
                    \Prosper202\Conversion\Ledger\ConversionSource::UNIVERSAL_PIXEL
                );
                if ($notCounted !== null) {
                    p202RespondJsonError(...$notCounted);
                }
                exit;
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

if(!$mysql['click_id']){
    p202RespondJsonError(404, 'SubID not found');
}

// integer click_id for safe SQL interpolation
$clickId = (int) $mysql['click_id'];

// The click's latest visit, which the conversion credits (p202PostbackClickSql()).
try {
    $cvar_sql_row = p202PreparedRow($db, p202PostbackClickSql(), [$clickId, $clickId], 0);
} catch (\Prosper202\Database\Exceptions\QueryException $cvarReadError) {
    record_mysql_error($db, 'reading click ' . $clickId, $cvarReadError->getMessage());
}
// A click found by a parameter an account lists is that account's (as on gpb.php).
$notTheListingAccounts = $cvar_sql_row && $adClickOwners !== null
    && !in_array((int) $cvar_sql_row['user_id'], $adClickOwners, true);
if (!$cvar_sql_row || $notTheListingAccounts) {
    p202RespondJsonError(404, 'Click data not found');
}

if ($purLinkSubid === null) {
    // Kept with how it was found, so a refused request can be recorded from the log.
    \Prosper202\InboundLog\RequestLog::current()?->matched($clickId, $matchedBy);
}

// Postback authentication: the click's account's token or signature, before anything is written.
p202RequirePostbackAuth($db, $cvar_sql_row['user_id'] ?? null, 'upx');

// The traffic source and cost, whose pixels announce it: the first visit's,
// when it is the same account's (p202ClickSourceSql()).
try {
    $source_row = p202PreparedRow($db, p202ClickSourceSql(), [$clickId, (int) $cvar_sql_row['user_id']], 0);
} catch (\Prosper202\Database\Exceptions\QueryException $sourceReadError) {
    record_mysql_error($db, 'reading click ' . $clickId . "'s traffic source", $sourceReadError->getMessage());
}
// The privacy setting in force for this visitor: the stricter of the
// install's and this click's account's (p202ApplyOwnerPrivacy()), before
// the conversion stores the address.
p202ApplyOwnerPrivacy($cvar_sql_row['user_id'] ?? null);
\Prosper202\InboundLog\RequestLog::current()?->account($cvar_sql_row['user_id'] ?? null);
if ($matchedBy === \Prosper202\Conversion\Ledger\MatchMethod::COOKIE && !\Prosper202\Identity\RequestSignals::consentGiven($_GET)) {
    // Only a cookie names the click, and the visitor refuses: the click keeps the refusal, and the sale is only counted.
    \Prosper202\Identity\ConsentRefusal::recordOnItsOwn(new \Prosper202\Database\Connection($db), $clickId, (int) $cvar_sql_row['user_id'], time());
    $notCounted = p202CountRefusedSale(
        $db,
        'upx',
        \Prosper202\Conversion\SameIpFallback::pixelAccount(new \Prosper202\Database\Connection($db), $_GET['cid'] ?? null, 'upx'),
        \Prosper202\Click\ClickId::parse($_GET['cid'] ?? null),
        $_GET,
        \Prosper202\Conversion\SentAmount::of($_GET['amount'] ?? null),
        \Prosper202\Conversion\Ledger\ConversionSource::UNIVERSAL_PIXEL
    );
    if ($notCounted !== null) {
        p202RespondJsonError(...$notCounted);
    }
    exit;
}
$mysql['payout'] = (string) ($cvar_sql_row['click_payout'] ?? '0');
$mysql['cpc'] = (string) ($source_row['click_cpc'] ?? '0');
$mysql['ppc_account_id'] = (string) ($source_row['ppc_account_id'] ?? '');

$sentAmount = \Prosper202\Conversion\SentAmount::of($_GET['amount'] ?? null);
if ($sentAmount->value !== null) {
	$mysql['use_pixel_payout'] = 1;
	$mysql['payout'] = $sentAmount->value;
}

// Raw: replaceTokens() encodes them, and no statement here reads them.
$adClickIds = \Prosper202\Click\AdClickIdColumns::of(
    \Prosper202\Repository\LookupRepositoryFactory::connection($db),
    $clickId
);

// The click's values as stored: replaceTokens() URL-encodes them (p202ConversionPixelTokens()).
$tokens = p202ConversionPixelTokens($clickId, $cvar_sql_row, $adClickIds, $mysql['cpc'], $mysql['payout']);

if (is_numeric($mysql['click_id'])) {

	$conv_time = time();
	$mysql['conv_time'] = $conv_time;

	// payout to record: pixel amount override if present, otherwise the click's own payout
	$click_payout_for_log = ($mysql['use_pixel_payout'] == 1)
		? (string) $sentAmount->value
		: (string) ($cvar_sql_row['click_payout'] ?? '0');

	// An event (plan §2.2): stored on the click and evaluated by its goals,
	// which record what they reach and tell the traffic source; the
	// browser pixels of that notification are this response. A campaign
	// without goals records its plain conversion below, as always.
	try {
		$webEvent = $purLinkSubid !== null
			? p202RecordPurLinkWebEvent($db, $purLinkSubid, (string) $purLinkKey, $_GET, \Prosper202\Conversion\Ledger\ConfirmedBy::NOTHING)
			: p202RecordWebEvent($db, $clickId, $_GET, $matchedBy, ['browser' => true, 'confirmed_by' => \Prosper202\Conversion\Ledger\ConfirmedBy::NOTHING]);
	} catch (\Throwable $webEventError) {
		error_log('upx: event recording failed for click ' . $clickId . ': ' . $webEventError->getMessage());
		p202RespondJsonError(500, 'Failed to record event');
	}
	if ($webEvent !== null && $webEvent['status'] !== 'no_goals') {
		p202RespondWebEvent($webEvent, 'upx', true);
		exit;
	}
	$eventName = $webEvent['event_name'] ?? null;

	if ($sentAmount->refusal !== null) {
		// The pixel answers as for every refusal; the inbound log says why nothing was recorded.
		p202RefuseAmount($db, $clickId, (int) $cvar_sql_row['user_id'], $_GET, $sentAmount->refusal);
		exit;
	}

	// Atomic + idempotent: locks the click, dedupes on transaction id, and
	// applies the click update and conversion_logs insert in one transaction.
	$conversionResult = ['conv_id' => 0, 'duplicate' => false];
	try {
	$conversionResult = p202RecordConversion(
		$db,
		[
			'click_id'        => $clickId,
			'user_id'         => (string) ($cvar_sql_row['user_id'] ?? '0'),
			'conv_time'       => $conv_time,
			'ip'              => p202StoredVisitorIp(),
			'pixel_type'      => 3,
			'user_agent'      => p202StoredUserAgent(),
			'click_payout'    => $click_payout_for_log,
			'event_name'      => $eventName,
			// Without a transaction id a reloaded pixel cannot be told apart
			// from a repeat, so it converts the click once; the writer checks
			// click_lead under the click lock (as gpx.php does).
			'once_per_click'  => p202ExtractTransactionId($_GET) === '',
            // Server postbacks queued with the row, sent below (as gpb.php).
            'notify_traffic_source' => true,
            // A refusal on this request: no destination is sent it.
            'consent_withheld' => !\Prosper202\Identity\RequestSignals::consentGiven($_GET),
            // A browser pixel proves nothing: its token is in the page.
            'confirmed_by' => \Prosper202\Conversion\Ledger\ConfirmedBy::NOTHING,
		],
		$matchedBy,
		(string) ($cvar_sql_row['click_cpa'] ?? ''),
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
		error_log('upx: conversion recording failed for click ' . $mysql['click_id'] . ': ' . $conversionError->getMessage());
		\Prosper202\InboundLog\RequestLog::current()?->refuse('failed', 'The conversion could not be recorded just now.');
	}
	$conversionId = $conversionResult['conv_id'];
	if ($conversionId > 0) {
		p202LinkConversionIdentity($db, $clickId, $_GET);
	}

	// Tell the traffic source after recording, and only about a conversion
	// that was newly recorded: the pixel used to fire first, so a reload of
	// the page notified the network again and a failed write notified it of
	// a conversion this install never kept.
	// An inferred click is announced to no ad platform (MatchMethod::isInferred()).
	if ($conversionId > 0 && !$matchedBy->isInferred() && !$conversionResult['duplicate'] && ($conversionResult['reverses_conv_id'] ?? 0) === 0 && $mysql['ppc_account_id']) {
		$tokens['transactionid'] = $conversionResult['transaction_id'] !== ''
			? $conversionResult['transaction_id']
			: $conversionResult['dedupe_key'];
		$tokens['payout'] = $conversionResult['payout'];
		$tokens['row_currency'] = $conversionResult['currency'];
		$tokens = \Prosper202\Conversion\TrafficSourcePixels::withConversionEventId(
			new \Prosper202\Database\Connection($db),
			$tokens,
			(int) ($cvar_sql_row['user_id'] ?? 0),
			(int) $clickId,
			(int) $conversionId,
			(string) $conversionResult['transaction_id']
		);
        // Markup only: the type-4 postbacks were queued with the conversion.
        echo p202FireTrafficSourcePixels(
            $db,
            (int) $mysql['ppc_account_id'],
            $tokens,
            null,
            false,
            static fn (): bool => p202ConversionMayTrack($db, $clickId, $_GET),
            // None at all for a visitor who refused consent, here or on any visit of the click.
            \Prosper202\Conversion\AdPlatformConsent::ofConversion(
                new \Prosper202\Database\Connection($db),
                (int) ($cvar_sql_row['user_id'] ?? 0),
                (int) $conversionId,
                !\Prosper202\Identity\RequestSignals::consentGiven($_GET)
            )
        )['markup'];
	}

}

// The queued server postbacks, once the answer has gone (or by the worker).
p202SendQueuedPostbacksAfterAnswer($db, (int) ($conversionId ?? 0));
