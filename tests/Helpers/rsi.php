<?php

/** The box of a profile page that shows the pilot's main organization, when the pilot does not hide it. */
const VISIBLE_ORGANIZATION = <<<'HTML'
    <div class="main-org right-col visibility-V"><span class="title">Main organization </span><div class="inner clearfix">
        <div class="thumb"><a href="/orgs/TESTORG"><img src="/media/abc123/heap_infobox/Test-Logo.png" /></a></div>
        <div class="info">
            <p class="entry"><a href="/orgs/TESTORG" class="value data10">Test &amp;  Company</a></p>
            <p class="entry"><span class="label">Spectrum Identification (SID)</span> <strong class="value">TESTORG</strong></p>
        </div>
    </div></div>
    HTML;

/**
 * A profile page as robertsspaceindustries.com sends it, reduced to what matters, about a made-up pilot.
 */
function rsiProfilePage(
    string $name = 'Sample_Vex',
    string $avatar = '/media/def456/heap_infobox/Face.jpg',
    string $bio = '',
    string $organization = '<div class="main-org right-col visibility-"><div class="empty">NO MAIN ORG FOUND IN PUBLIC RECORDS</div></div>',
): string {
    $bio = $bio === '' ? '' : "<div class=\"entry bio\"><span class=\"label\">Bio</span><div class=\"value\">{$bio}</div></div>";

    return <<<HTML
        <!DOCTYPE html>
        <html><body><div id="contentbody" class="public-profile"><div class="profile-content overview-content clearfix">
            <p class="entry citizen-record"><span class="label">UEE Citizen Record</span> <strong class="value">#100001</strong></p>
            <div class="box-content profile-wrapper clearfix"><div class="inner-bg clearfix">
                <div class="profile left-col"><span class="title">Profile </span><div class="inner clearfix">
                    <div class="thumb"><img src="{$avatar}" /></div>
                    <div class="info">
                        <p class="entry"><strong class="value">The Sample Pilot</strong></p>
                        <p class="entry"><span class="label">Handle name</span> <strong class="value">{$name}</strong></p>
                        <p class="entry"><span class="icon"><img src="/media/ghi789/heap_thumb/Rank.png"/></span> <span class="value">Civilian</span></p>
                    </div>
                </div></div>
                {$organization}
            </div></div>
            <div class="left-col"><div class="inner">
                <p class="entry"><span class="label">Enlisted</span> <strong class="value">Jan 1, 2020</strong></p>
            </div></div>
            <div class="right-col"><div class="inner">{$bio}</div></div>
        </div></div></body></html>
        HTML;
}
