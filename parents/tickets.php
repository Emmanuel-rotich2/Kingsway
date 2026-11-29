<?php
declare(strict_types=1);
/* Help & Tickets — a parent raises a ticket (fees, a child's class, learning,
   welfare, transport, meals, the portal) and follows the school's reply.
   Shares the ticket desk with staff: js/pages/incident_tickets.js. */
$parentPageTitle  = 'Help & Tickets';
$parentActive     = 'tickets';
$parentPageScript = 'parents/tickets';
$parentSidebar    = false;
require __DIR__ . '/_head.php';
// The staff page is the single markup source; it reads data-mode for parents.
ob_start();
require dirname(__DIR__) . '/pages/incident_tickets.php';
$ticketMarkup = (string) ob_get_clean();
$ticketMarkup = str_replace('id="ticketsPage"', 'id="ticketsPage" data-mode="parent"', $ticketMarkup);
?>
<div class="container pp-container">
<?= $ticketMarkup ?>
</div>
<?php require __DIR__ . '/_foot.php'; ?>
