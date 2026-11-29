/**
 * js/pages/parents/tickets.js — parent Help & Tickets. Checks the parent's
 * sign-in, then starts the shared ticket desk in parent mode.
 */
(function () {
  'use strict';
  async function start() {
    var P = window.ParentCommon;
    if (P && typeof P.ensureAuth === 'function' && !(await P.ensureAuth())) return;
    if (window.IncidentTicketDesk) window.IncidentTicketDesk.init();
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
  else start();
})();
