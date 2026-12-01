<?php
/*
 * TPSL website – database login for enquiry.php
 *
 * 1. Fill in the values you created in cPanel → MySQL Database Wizard.
 * 2. Rename this file to  tpsl-db-config.php
 * 3. Upload it to your cPanel HOME folder (the folder that CONTAINS public_html),
 *    NOT inside public_html, so it can never be opened from the web.
 */
return [
    'host' => 'localhost',
    'name' => 'CPANELUSER_tpsl',        // database name, e.g. pdkt08yzgtr0_tpsl
    'user' => 'CPANELUSER_tpslweb',     // database user, e.g. pdkt08yzgtr0_tpslweb
    'pass' => 'PASTE-THE-PASSWORD-HERE',

    // Mailbox(es) that receive each enquiry by email
    'recipients' => ['sales@tpsl.in'],
];
