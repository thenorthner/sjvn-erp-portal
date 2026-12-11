<?php
/* SJVN's web portals, shared by portal.php and search.php. Moved here unchanged from portal.php. */
/* name, host as shown, URL, icon ('sap' prints the SAP logo), what it is for, office network only */
$portals = [
    ['Employee Self Service', 'portal.sjvn.co.in:44300', 'https://portal.sjvn.co.in:44300/irj/portal', 'sap', 'Leave, payslips, claims and your own records.', false],
    ['Management SAC dashboard', 'sjvn.ap10.hcs.cloud.sap', 'https://sjvn.ap10.hcs.cloud.sap', 'sap', 'SAP Analytics Cloud dashboards for the management team.', false],
    ['BI dashboard', '10.10.237.79:8080', 'http://10.10.237.79:8080/BOE/BI', 'sap', 'SAP BusinessObjects reports, served on the SJVN intranet.', true],
    ['Gate pass', 'gatepass.sjvn.co.in', 'https://gatepass.sjvn.co.in', 'door-open', 'Visitor and material passes for offices and project sites.', false],
    ['Ex-employee app', 'connect.sjvn.co.in', 'https://connect.sjvn.co.in', 'id-card', 'Pension and service records for retired employees.', false],
];
