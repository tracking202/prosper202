<?php
declare(strict_types=1);

// A Shopify order webhook, which paid 1.9.56 took at this URL, is verified and recorded by shopify.php.
if (isset($_SERVER['HTTP_X_SHOPIFY_HMAC_SHA256']) || isset($_SERVER['HTTP_X_SHOPIFY_TOPIC'])) {
	require __DIR__ . '/shopify.php';
	exit;
}

header('P3P: CP="Prosper202 does not have a P3P policy"');
include_once(substr(__DIR__, 0,-19) . '/202-config/connect2.php');
include_once(substr(__DIR__, 0,-19) . '/202-config/class-dataengine-slim.php');
include_once(substr(__DIR__, 0,-19) . '/202-config/static-endpoint-helpers.php');
p202InboundLogWatch($db, 'gpb');
// getUrl() for server-side postback pixels (not pulled in by connect2.php)
include_once(substr(__DIR__, 0,-19) . '/202-config/functions-tracking202api.php');

//get the aff_camapaign_id
$mysql['user_id'] = 1;
$mysql['use_pixel_payout'] = 0;
$mysql['cid'] = 0;
$mysql['click_id'] = 0;

// Query string, then a form-encoded POST body (as paid 1.9.56 read): the query wins a name both send.
// A signed request reads its query alone: p202_sig signs nothing else.
$signedQuery = \Prosper202\Conversion\PostbackAuth\PresentedCredentials::fromQueryString((string) ($_SERVER['QUERY_STRING'] ?? ''))->signature !== null;
$request = p202PostbackRequest($_GET, $signedQuery ? [] : $_POST);
// The log keeps the request as read here, a form post's body included (redacted as the query is).
\Prosper202\InboundLog\RequestLog::current()?->request($request);

// The click: an exact positive integer from subid (or sid), or a 404.
// is_numeric() plus a cast used to turn "123.9" into click 123, and a
// subid of 0 fell back to "the last click from this IP" — for a
// server-to-server postback, the network's own server.
$parsedClickId = p202ParseSubid($request['subid'] ?? null) ?? p202ParseSubid($request['sid'] ?? null);
// The subid named the click, unless p202ClickByAdClickId() finds it below.
$matchedBy = \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID;
// The accounts a click found by a parameter an account lists may belong to; null for any.
$adClickOwners = null;
$legacyPurLink = null;
$signedPurLink = null;
$signedPurLinkValue = null;
$purLinkKey = null;
// As for a plain id, sid is read when subid names no click in any form.
$rawSubid = $request['subid'] ?? $request['sid'] ?? null;
foreach (['subid', 'sid'] as $subidName) {
    $subidValue = $request[$subidName] ?? null;
    if (\Prosper202\Click\ClickRef::parse($subidValue) !== null
        || (is_string($subidValue) && \Prosper202\Click\PurLinkSubid::legacy($subidValue) !== null)) {
        $rawSubid = $subidValue;
        break;
    }
}
$signedPurLinkRead = $parsedClickId === null ? p202VerifyPurLinkSubid($db, $rawSubid, 'gpb') : null;
if ($signedPurLinkRead !== null) {
    $signedPurLink = $signedPurLinkRead['claims'];
    $purLinkKey = $signedPurLinkRead['key'];
    $parsedClickId = $signedPurLink['click_id'];
    $signedPurLinkValue = $rawSubid;
}
if ($parsedClickId === null) {
    $legacyValue = $rawSubid;
    if (is_string($legacyValue)) {
        try {
            $legacyPurLink = (new \Prosper202\Click\PurLinkLegacySubid(
                \Prosper202\Repository\LookupRepositoryFactory::connection($db)
            ))->resolve($legacyValue);
        } catch (\Throwable $legacyError) {
            error_log('gpb: legacy PurLink lookup failed: ' . $legacyError->getMessage());
            p202RespondJsonError(500, 'Failed to read SubID');
        }
    }
    if ($legacyPurLink === null) {
        // No SubID at all (empty, or the network's unfilled macro): the one click carrying an ad click id sent back.
        $adClick = p202ClickByAdClickId($db, $request, 'gpb');
        if ($adClick === null) {
            p202RespondJsonError(404, 'SubID not found');
        }
        $parsedClickId = $adClick['click_id'];
        $adClickOwners = $adClick['owners'];
        $matchedBy = \Prosper202\Conversion\Ledger\MatchMethod::AD_CLICK_ID;
    } else {
        $parsedClickId = $legacyPurLink['click_id'];
    }
}
$mysql['click_id'] = (string) $parsedClickId;
if ($signedPurLink === null && $legacyPurLink === null) {
    // The click and how it was found (its subid, or an ad click id sent back), kept so a refused request can be recorded from the log.
    \Prosper202\InboundLog\RequestLog::current()?->matched($parsedClickId, $matchedBy);
}

// The click's latest visit, which the conversion credits (p202PostbackClickSql()).
try {
    $cvar_sql_row = p202PreparedRow($db, p202PostbackClickSql(), [$parsedClickId, $parsedClickId], 0);
} catch (\Prosper202\Database\Exceptions\QueryException $cvarReadError) {
    record_mysql_error($db, 'reading click ' . $parsedClickId, $cvarReadError->getMessage());
}
// A click found by a parameter an account lists is that account's.
$notTheListingAccounts = $cvar_sql_row && $adClickOwners !== null
    && !in_array((int) $cvar_sql_row['user_id'], $adClickOwners, true);
$notThePurLinksAccount = $cvar_sql_row && $signedPurLink !== null
    && (int) $cvar_sql_row['user_id'] !== $signedPurLink['user_id'];
if (!$cvar_sql_row || $notTheListingAccounts || $notThePurLinksAccount) {
	p202RespondJsonError(404, 'Click data not found');
}

// Postback authentication: the click's account's token or signature, before anything is written.
p202RequirePostbackAuth($db, $cvar_sql_row['user_id'] ?? null, 'gpb', $request);
// What the request proved is kept with what it records, whatever the account's mode.
$confirmedBy = p202PostbackConfirmedBy($db, $cvar_sql_row['user_id'] ?? null, 'gpb');

// The traffic source and cost, whose pixels announce it: the first visit's,
// when it is the same account's (p202ClickSourceSql()).
try {
    $source_row = p202PreparedRow($db, p202ClickSourceSql(), [$parsedClickId, (int) $cvar_sql_row['user_id']], 0);
} catch (\Prosper202\Database\Exceptions\QueryException $sourceReadError) {
    record_mysql_error($db, 'reading click ' . $parsedClickId . "'s traffic source", $sourceReadError->getMessage());
}
// The privacy setting in force for this visitor: the stricter of the
// install's and this click's account's (p202ApplyOwnerPrivacy()), before
// the address is stored or a cookie set.
p202ApplyOwnerPrivacy($cvar_sql_row['user_id'] ?? null);
// The copy above was taken before the consent cookies were read, which a gpb fired by a browser brings.
$request = p202WithConsentCookies($request);
\Prosper202\InboundLog\RequestLog::current()?->account($cvar_sql_row['user_id'] ?? null);
$mysql['payout'] = (string) ($cvar_sql_row['click_payout'] ?? '');
$mysql['cpc'] = (string) ($source_row['click_cpc'] ?? '');
$mysql['ppc_account_id'] = (string) ($source_row['ppc_account_id'] ?? '');

$sentAmount = \Prosper202\Conversion\SentAmount::of($request['amount'] ?? null);
if ($sentAmount->value !== null
	&& !\Prosper202\Conversion\Ledger\ReversalStatus::takesBackAll($request['status'] ?? null, $sentAmount->value)) {
	$mysql['use_pixel_payout'] = 1;
	$mysql['payout'] = $sentAmount->value;
}

// Raw: replaceTokens() encodes them, and no statement here reads them.
$adClickIds = \Prosper202\Click\AdClickIdColumns::of(
    \Prosper202\Repository\LookupRepositoryFactory::connection($db),
    $parsedClickId
);

// The click's values as stored: replaceTokens() URL-encodes them (p202ConversionPixelTokens()).
$tokens = p202ConversionPixelTokens($parsedClickId, $cvar_sql_row, $adClickIds, $mysql['cpc'], $mysql['payout']);

$conv_time = time();
$mysql['conv_time'] = $conv_time;

// Record first, then tell the traffic source. The pixel used to fire before
// the conversion was recorded, so a retried postback notified the network
// again, a failed write notified it of a conversion this install never
// kept, and no transaction id was available to send. Now the network hears
// about exactly the conversions that were newly recorded, each with its id.
//
// Atomic + idempotent: locks the click, dedupes on its ledger key, and
// writes the row and the click's recomputed value in one transaction.
// An event (plan §2.2): `event=` names what happened, and the click's goals
// decide what it is worth — stored and evaluated by the goal engine, which
// records what the goals reach and tells the traffic source itself. A
// campaign without goals records its plain conversion below, as it always
// has, with the event's name kept on the row.
try {
    $webEvent = $signedPurLinkValue !== null
        ? p202RecordPurLinkWebEvent($db, $signedPurLinkValue, $purLinkKey, $request, $confirmedBy)
        : p202RecordWebEvent($db, (int) $mysql['click_id'], $request, $matchedBy, [
            'browser' => false,
            'expected_campaign_id' => $legacyPurLink['campaign_id'] ?? null,
            'confirmed_by' => $confirmedBy,
        ]);
} catch (\Throwable $webEventError) {
	error_log('gpb: event recording failed for click ' . $mysql['click_id'] . ': ' . $webEventError->getMessage());
	p202RespondJsonError(500, 'Failed to record event');
}
if ($webEvent !== null && $webEvent['status'] !== 'no_goals') {
	p202RespondWebEvent($webEvent, 'gpb');
	exit;
}
$eventName = $webEvent['event_name'] ?? null;

if ($sentAmount->refusal !== null) {
	// Never recorded at the campaign's payout: the sender named another amount.
	p202RefuseAmount($db, (int) $mysql['click_id'], (int) $cvar_sql_row['user_id'], $request, $sentAmount->refusal);
	p202RespondJsonError(422, $sentAmount->refusal);
}

$reversal = p202ExtractReversal($request);
$pixelTypes = new \ArrayObject();
try {
	$conversionResult = p202RecordConversion(
		$db,
		[
			'click_id'        => (int) $mysql['click_id'],
            'expected_campaign_id' => $legacyPurLink['campaign_id'] ?? null,
			'user_id'         => (string) ($cvar_sql_row['user_id'] ?? '0'),
			'conv_time'       => $conv_time,
			'ip'              => p202StoredVisitorIp(),
			'pixel_type'      => 2,
			'user_agent'      => p202StoredUserAgent(),
			'click_payout'    => ($mysql['use_pixel_payout'] == 1) ? (string) $sentAmount->value : '',
			'source'          => \Prosper202\Conversion\Ledger\ConversionSource::POSTBACK->value,
			'reversal'        => $reversal['reversal'],
			'reversal_ref'    => $reversal['reversal_ref'],
			'event_name'      => $eventName,
			// Without a transaction id a retried postback cannot be told apart
			// from a repeat, so it converts the click once; the writer checks
			// click_lead under the click lock (as gpx.php does). A reversal
			// always names its sale's transaction id.
			'once_per_click'  => p202ExtractTransactionId($request) === '',
            // The traffic source's server postbacks are queued with the row,
            // in its transaction, and sent below; see after the record.
            'notify_traffic_source' => true,
            // The visitor's refusal, relayed: no destination is sent it.
            'consent_withheld' => !\Prosper202\Identity\RequestSignals::consentGiven($request),
            'confirmed_by' => $confirmedBy,
		],
		$matchedBy,
		(string) ($cvar_sql_row['click_cpa'] ?? ''),
		$mysql['use_pixel_payout'] == 1,
		($mysql['use_pixel_payout'] == 1) ? (string) $sentAmount->value : '',
		p202ExtractTransactionId($request),
		p202ExtractCustomer($request),
		p202ExtractItems($request),
        $signedPurLinkValue,
        $purLinkKey,
		// An account that asks for it is answered once the postback is kept; it is recorded below.
		// A browser pixel carries the recorded amount, so a click whose traffic source has one is not.
		static fn (array $recording): ?int => p202AcceptPostback($db, 'gpb', $recording, $request, static function () use ($db, $mysql, $pixelTypes): bool {
			$pixelTypes->exchangeArray(p202TrafficSourcePixelTypes($db, (int) $mysql['ppc_account_id']));
			return in_array($pixelTypes->getArrayCopy(), [[], [4]], true);
		}),
	);
} catch (\Prosper202\Conversion\PurLinkCampaignChanged $campaignError) {
    p202RespondJsonError(404, 'SubID no longer matches the campaign');
} catch (\Prosper202\Conversion\Ledger\AmountOutOfRange $amountError) {
	// Not a failure to retry: the same amount would be refused again (Y5N2).
    \Prosper202\InboundLog\RequestLog::current()?->refuse('amount_out_of_range', $amountError->getMessage(), 422);
	p202RespondJsonError(422, $amountError->getMessage());
} catch (\InvalidArgumentException | \Prosper202\Ltv\LtvInputException $valueError) {
	// An amount, order number or customer that cannot be read: sent again, it would be refused again.
	p202RespondJsonError(422, $valueError->getMessage());
} catch (\Prosper202\Conversion\Ledger\ReversalException $reversalError) {
	p202RespondJsonError(
		match ($reversalError->kind) {
			\Prosper202\Conversion\Ledger\ReversalException::CONFLICT => 422,
			// Recorded once a rate is kept: a sender that retries failures sends it again.
			\Prosper202\Conversion\Ledger\ReversalException::NO_RATE => 503,
			default => 404,
		},
		$reversalError->getMessage()
	);
} catch (\Throwable $conversionError) {
	// A non-2xx, so a sender that retries only failures does not treat an
	// unrecorded conversion as accepted and drop it for good.
	error_log('gpb: conversion recording failed for click ' . $mysql['click_id'] . ': ' . $conversionError->getMessage());
	p202RespondJsonError(500, 'Failed to record conversion');
}
if (isset($conversionResult['receipt_id'])) {
	if ($pixelTypes->getArrayCopy() === [4]) {
		p202AnswerPostbackSuccessful();
	}
	p202WorkPostbacksAfterAnswer($db, (int) $cvar_sql_row['user_id'], $conversionResult['receipt_id']);
	exit;
}
$conversionId = $conversionResult['conv_id'];
if ($conversionId > 0) {
	p202LinkConversionIdentity($db, (int) $mysql['click_id'], $request);
}
$newlyRecorded = $conversionId > 0 && !$conversionResult['duplicate'];

// The server postbacks were queued with the conversion. They go out after
// this answer (p202SendQueuedPostbacksAfterAnswer(), at the end) or from the worker.

// A reversal nets an earlier sale; announcing it to the traffic source as a
// conversion would tell the network about a sale that was taken back.
if ($newlyRecorded && $conversionResult['reverses_conv_id'] === 0 && $mysql['ppc_account_id']) {
	$tokens['transactionid'] = $conversionResult['transaction_id'] !== ''
		? $conversionResult['transaction_id']
		: $conversionResult['dedupe_key'];
	// This conversion's amount, not the click's cached total, which in an
	// accumulating campaign is the sum of every conversion so far.
	$tokens['payout'] = $conversionResult['payout'];
	$tokens['row_currency'] = $conversionResult['currency'];
	$tokens = \Prosper202\Conversion\TrafficSourcePixels::withConversionEventId(
		new \Prosper202\Database\Connection($db),
		$tokens,
		(int) ($cvar_sql_row['user_id'] ?? 0),
		(int) $mysql['click_id'],
		(int) $conversionId,
		(string) $conversionResult['transaction_id']
	);
    // Markup only: the type-4 postbacks were queued.
    $fired = p202FireTrafficSourcePixels(
        $db,
        (int) $mysql['ppc_account_id'],
        $tokens,
        null,
        false,
        static fn (): bool => p202ConversionMayTrack($db, (int) $mysql['click_id'], $request),
        // None at all for a visitor who refused consent, here or on any visit of the click.
        \Prosper202\Conversion\AdPlatformConsent::ofConversion(
            new \Prosper202\Database\Connection($db),
            (int) ($cvar_sql_row['user_id'] ?? 0),
            (int) $conversionId,
            !\Prosper202\Identity\RequestSignals::consentGiven($request)
        )
    );
	if (array_intersect($fired['types'], [1, 2, 3, 4]) !== []) {
		header('HTTP/1.1 202 Accepted', true, 202);
	}
	echo $fired['markup'];
	if (in_array(4, $fired['types'], true)) {
		p202AnswerPostbackSuccessful();
	}
}

p202SendQueuedPostbacksAfterAnswer($db, $conversionId);
