<?php

declare(strict_types=1);

namespace Prosper202\AccountHealth;

/**
 * A made-up Google Ads export (a roofing business's campaign, keyword and
 * search terms reports, as Google Ads downloads them) for a first look at
 * Account Health before an export of one's own is at hand. Every name and
 * number in it is invented; it is checked on its own conversion counts,
 * never on a traffic source's tracked sales.
 */
final class SampleExport
{
    public const string TEXT = <<<'CSV'
        Campaign report
        "November 1, 2026 - November 30, 2026"
        Campaign,Campaign type,Campaign status,Status,Budget,Bid strategy type,Location options,Networks,Impr.,Clicks,Cost,Conversions,Search impr. share,Search lost IS (budget),Search lost IS (rank)
        Roofing - Repair,Search,Enabled,Limited by budget,$90.00,Maximize conversions,Presence or interest,"Google search, Search partners, Display Network","24,300","1,610","$4,180.00",88.00,44.00%,36.00%,20.00%
        Roofing - Replacement,Search,Enabled,Eligible,$120.00,Target CPA,Presence,Google search,"18,900","1,020","$3,560.00",31.00,61.00%,< 10%,31.00%
        Gutters,Search,Enabled,Eligible,$40.00,Maximize clicks,Presence,Google search,"9,800",640,"$1,120.00",0.00,72.00%,< 10%,22.00%
        Brand,Search,Enabled,Eligible,$20.00,Manual CPC,Presence,Google search,"3,100","1,240",$410.00,96.00,94.00%,< 10%,< 10%
        Total: Campaigns,,,,,,,,"56,100","4,510","$9,270.00",215.00,,,

        Search keyword report
        "November 1, 2026 - November 30, 2026"
        Keyword,Match type,Campaign,Ad group,Status,Quality Score,Exp. CTR,Ad relevance,Landing page exp.,Impr.,Clicks,Cost,Conversions
        [roof repair near me],Exact match,Roofing - Repair,Roof Repair,Eligible,8,Above average,Above average,Average,"5,200",420,"$1,010.00",29.00
        """roof leak repair""",Phrase match,Roofing - Repair,Roof Repair,Eligible,7,Average,Above average,Average,"4,100",300,$790.00,21.00
        [emergency roof repair],Exact match,Roofing - Repair,Emergency,Eligible,7,Average,Above average,Average,"2,600",210,$640.00,17.00
        roof repair,Broad match,Roofing - Repair,Roof Repair,Eligible,4,Below average,Average,Below average,"6,900",380,$960.00,14.00
        """shingle repair""",Phrase match,Roofing - Repair,Roof Repair,Eligible,6,Average,Average,Average,"2,400",150,$420.00,7.00
        roofing contractor,Broad match,Roofing - Repair,Contractors,Eligible,3,Below average,Below average,Below average,"3,100",150,$360.00,0.00
        [roof replacement],Exact match,Roofing - Replacement,Replacement,Eligible,7,Average,Above average,Average,"5,600",310,"$1,080.00",14.00
        """new roof""",Phrase match,Roofing - Replacement,Replacement,Eligible,6,Average,Average,Average,"4,300",230,$790.00,9.00
        """roof replacement cost""",Phrase match,Roofing - Replacement,Cost,Eligible,5,Average,Average,Below average,"6,100",360,"$1,380.00",0.00
        metal roofing,Broad match,Roofing - Replacement,Metal,Eligible,4,Below average,Average,Average,"2,900",120,$310.00,8.00
        [gutter cleaning],Exact match,Gutters,Cleaning,Eligible,6,Average,Above average,Average,"4,200",310,$520.00,0.00
        gutter guards,Broad match,Gutters,Guards,Eligible,5,Average,Average,Average,"5,600",330,$600.00,0.00
        [acme roofing],Exact match,Brand,Brand,Eligible,10,Above average,Above average,Above average,"3,100","1,240",$410.00,96.00

        Search terms report
        "November 1, 2026 - November 30, 2026"
        Search term,Match type,Added/Excluded,Campaign,Ad group,Impr.,Clicks,Cost,Conversions
        roof repair near me,Exact match,Added,Roofing - Repair,Roof Repair,"4,900",400,$960.00,28.00
        how to fix a roof leak yourself,Phrase match (close variant),None,Roofing - Repair,Roof Repair,"1,300",96,$250.00,0.00
        roofing jobs,Broad match,None,Roofing - Repair,Contractors,900,61,$140.00,0.00
        roof replacement cost calculator,Phrase match,None,Roofing - Replacement,Cost,"2,800",170,$650.00,0.00
        free roof inspection,Broad match,None,Roofing - Repair,Roof Repair,700,44,$110.00,3.00
        emergency roof repair,Exact match,Added,Roofing - Repair,Emergency,"2,400",200,$610.00,16.00
        CSV;

    private function __construct()
    {
    }
}
