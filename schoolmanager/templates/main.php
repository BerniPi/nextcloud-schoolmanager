<?php

declare(strict_types=1);

use OCP\Util;

// Nextcloud-Templates greifen Controller-Parameter über $_['key'] auf.
$_ = $_ ?? [];
$role = (string)($_['role'] ?? 'student');

Util::addScript('schoolmanager', 'schoolmanager-main');
if ($role === 'teacher') {
	// pdfjs-dist wird nur für die KI-Vorkontrolle der Lehrkräfte gebraucht.
	Util::addScript('schoolmanager', 'schoolmanager-pdf');
}
Util::addStyle('schoolmanager', 'schoolmanager-main');
?>
<div id="schoolmanager-root">
	<div id="schoolmanager-app"></div>
</div>
