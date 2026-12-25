<?php
declare(strict_types=1);
include_once(substr(__DIR__, 0,-21) . '/202-config/connect.php');
include_once(substr(__DIR__, 0,-21) . '/202-config/ReportSummaryForm.class.php');
require_once(substr(__DIR__, 0,-21) . '/202-config/functions-ui-overview.php');

AUTH::require_user();

// Draw the view the page rendered, not whatever the stored filters say by
// now (ReportView); a request that carries none reads the stored ones.
$reportView = p202_report_view_begin(array_keys(p202_overview_groupings()));
// The user's other pages wait for the session's lock.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

//set the timezone for this user.
	AUTH::set_timezone($_SESSION['user_timezone']);

//grab the users date range preferences
	$time = grab_timeframe();
	// grab_timeframe() answers integers; under strict_types the escaper
	// refuses them, which made this download a fatal error on every request.
	$mysql['to'] = $db->real_escape_string((string)$time['to']);
	$mysql['from'] = $db->real_escape_string((string)$time['from']);


//show real or filtered clicks
	$mysql['user_id'] = $db->real_escape_string((string)$_SESSION['user_id']);
	$user_sql = "SELECT * FROM 202_users_pref WHERE user_id=".$mysql['user_id'];
	$user_result = _mysqli_query($user_sql);
	if (!$user_result) { record_mysql_error($user_sql); }
	$user_row = \Prosper202\DataEngine\ReportView::apply($user_result->fetch_assoc() ?? [], $_SESSION['user_id']);

	$html['user_pref_group_1'] = htmlentities((string)($user_row['user_pref_group_1'] ?? ''), ENT_QUOTES, 'UTF-8');
	$html['user_pref_group_2'] = htmlentities((string)($user_row['user_pref_group_2'] ?? ''), ENT_QUOTES, 'UTF-8');
	$html['user_pref_group_3'] = htmlentities((string)($user_row['user_pref_group_3'] ?? ''), ENT_QUOTES, 'UTF-8');
	$html['user_pref_group_4'] = htmlentities((string)($user_row['user_pref_group_4'] ?? ''), ENT_QUOTES, 'UTF-8');

	if ($user_row['user_cpc_or_cpv'] == 'cpv') {
		$cpv = true;
	} else {
		$cpv = false;
	}
	
	$summary_form = new ReportSummaryForm();
	$summary_form->setDetails([$user_row['user_pref_group_1'],$user_row['user_pref_group_2'],$user_row['user_pref_group_3'],$user_row['user_pref_group_4']]);
	$summary_form->setDetailsSort([ReportBasicForm::SORT_NAME]);
	$summary_form->setDisplayType([ReportBasicForm::DISPLAY_TYPE_TABLE]);
	$summary_form->setStartTime($mysql['from']);
	$summary_form->setEndTime($mysql['to']);

	$mysql['user_id'] = $db->real_escape_string((string)$_SESSION['user_id']);

	$info_sql = $summary_form->getQuery($mysql['user_id'],$user_row);
	$info_result = _mysqli_query($info_sql);
	if (!$info_result) { record_mysql_error($info_sql); }
	while ($row = $info_result->fetch_assoc()) {
		$summary_form->addReportData($row);
	}

	header("Content-type: application/octet-stream");
	header("Content-Disposition: attachment; filename=T202_group_overview_" . time() . ".xls");
	header("Pragma: no-cache");
	header("Expires: -1");
	ReportBasicForm::echoCell("Group Overview Report for " . date("m/d/Y", strtotime($summary_form->getStartDate())) . " to " . date("m/d/Y", strtotime($summary_form->getEndDate())));
	ReportBasicForm::echoRow();
	ReportBasicForm::echoCell($summary_form->getRanOn());
	ReportBasicForm::echoRow();
	// The file is read without its page: it says which currency its money is
	// in, and what else the period holds that its figures add as recorded.
	$money = \Prosper202\Conversion\Ledger\RevenueCurrencies::forExport($db, \Prosper202\DataEngine\DataScope::userId() ?? 0, (int) $time['from'], (int) $time['to']);
	ReportBasicForm::echoCell('Currency: ' . $money['currency']
		. ($money['others'] === '' ? '' : '. Other currencies in this period, added as recorded and not converted: ' . $money['others']));
	ReportBasicForm::echoRow();
	ReportBasicForm::echoRow();

	if (count($summary_form->getReportData()->getChildArrayBySort()) > 0) {
		$summary_form->getExportRowHeaderHtml();
		
		/* @var $summary_form_detail_1 Form */
		foreach ($summary_form->getReportData()->getChildArrayBySort() as $summary_form_detail_1) {
			if (count($summary_form_detail_1->getChildArrayBySort()) > 0) {
				/* @var $summary_form_detail_2 Form */
				foreach ($summary_form_detail_1->getChildArrayBySort() as $summary_form_detail_2) {
					if (count($summary_form_detail_2->getChildArrayBySort()) > 0) {
						/* @var $summary_form_detail_3 Form */
						foreach ($summary_form_detail_2->getChildArrayBySort() as $summary_form_detail_3) {
							if (count($summary_form_detail_3->getChildArrayBySort()) > 0) {
								/* @var $summary_form_detail_4 Form */
								foreach ($summary_form_detail_3->getChildArrayBySort() as $summary_form_detail_4) {
									if (count($summary_form_detail_4->getChildArrayBySort()) > 0) {
										/* @var $summary_form_detail_5 Form */
										foreach ($summary_form_detail_4->getChildArrayBySort() as $summary_form_detail_5) {
											$summary_form->getExportRowHtml($summary_form_detail_5);
										}
									} else {
										$summary_form->getExportRowHtml($summary_form_detail_4);
									}
								}
							} else {
								$summary_form->getExportRowHtml($summary_form_detail_3);
							}
						}
					} else {
						$summary_form->getExportRowHtml($summary_form_detail_2);
					}
				}
			} else {
				$summary_form->getExportRowHtml($summary_form_detail_1);
			}
		}
	} else {
		ReportBasicForm::echoCell("no data for this selected date range");
		ReportBasicForm::echoRow();
	}
