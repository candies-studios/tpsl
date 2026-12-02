<?php
/*
 * TPSL website – private settings for enquiry.php
 *
 * 1. Fill in the values below.
 * 2. Rename this file to  tpsl-db-config.php
 * 3. Upload it to your cPanel HOME folder (the folder that CONTAINS public_html),
 *    NOT inside public_html, so it can never be opened from the web.
 *    (If you already have tpsl-db-config.php there, just add the Zoho lines to it.)
 */
return [
    // ---- MySQL database (cPanel → MySQL Database Wizard) ----
    'host' => 'localhost',
    'name' => 'CPANELUSER_tpsl',        // database name, e.g. pdkt08yzgtr0_tpsl
    'user' => 'CPANELUSER_tpslweb',     // database user, e.g. pdkt08yzgtr0_tpslweb
    'pass' => 'PASTE-THE-PASSWORD-HERE',

    // ---- Mailbox(es) that receive each enquiry by email ----
    'recipients' => ['sales@tpsl.in'],

    // ---- Zoho CRM (from the Zoho freelancer; Self Client, scope ZohoCRM.modules.leads.CREATE) ----
    // Leave these empty to keep Zoho switched off: enquiries are then only saved + emailed.
    'zoho_client_id'     => '',
    'zoho_client_secret' => '',
    'zoho_refresh_token' => '',

    // Optional: only if a Zoho "Nature_of_Enquiry" picklist value differs from the website wording.
    // 'zoho_enquiry_map' => [
    //     'In-Store Payments (POS, Soft POS, Sound Box)' => 'In-Store Payments',
    // ],
];
