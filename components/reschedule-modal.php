<?php
// "Reschedule interview" window, shared by the Calendar and the Applications page.
// Any button with data-reschedule='{"app":12,"name":"…","role":"…","at":"2026-12-18T13:00","duration":30,
// "mode":"in_person","where":"…","who_id":5,"who_name":"…","when":"Fri 18 Dec, 1:00 PM"}' opens it
// (scripts/reschedule.js). Saving goes to api/interviews.php, which checks the time, updates the interview,
// records the move in the status history and the audit log, and notifies the interviewer.
require_once __DIR__ . '/../services/tracking.php';
$rsPeople = tbl_ready('apptrack_interviews')
    ? db()->query("SELECT id, name FROM dbo.apptrack_users WHERE status = 'active'" . rb_and('user') . ' ORDER BY name')->fetchAll()
    : [];
?>
<div class="modal fade" id="rescheduleModal" tabindex="-1" aria-labelledby="rsTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-lg">
    <form class="modal-content" id="rescheduleForm" data-api="<?= url('api/interviews.php') ?>" novalidate>
      <input type="hidden" name="csrf" value="<?= csrf() ?>">
      <input type="hidden" name="action" value="reschedule">
      <input type="hidden" name="application_id" value="">
      <div class="modal-header">
        <div class="min-w-0">
          <h2 class="modal-title h5" id="rsTitle">Reschedule interview</h2>
          <div class="text-body-secondary text-truncate" id="rsWho"></div>
        </div>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <p class="rs-current" id="rsCurrent"></p>
        <div class="row g-4">
          <!-- Pick the day and time on the calendar (flatpickr, loaded by scripts/reschedule.js;
               if it cannot load, this stays the browser's own date-and-time field) -->
          <div class="col-md-6 rs-pick">
            <label class="form-label" for="rs-at">New date and time <span class="req" aria-hidden="true">*</span></label>
            <input class="form-control" type="datetime-local" id="rs-at" name="interview_at" required step="300">
          </div>
          <div class="col-md-6">
            <div class="row g-3">
              <div class="col-6">
                <label class="form-label" for="rs-duration">Length</label>
                <select class="form-select" id="rs-duration" name="interview_duration"><?php foreach (INTERVIEW_DURATIONS as $m0): ?><option value="<?= $m0 ?>"><?= $m0 ?> min</option><?php endforeach; ?></select>
              </div>
              <div class="col-6">
                <label class="form-label" for="rs-mode">Held</label>
                <select class="form-select" id="rs-mode" name="interview_mode"><?php foreach (INTERVIEW_MODES as $k0 => $l0): ?><option value="<?= e($k0) ?>"><?= e($l0) ?></option><?php endforeach; ?></select>
              </div>
              <div class="col-12">
                <label class="form-label" for="rs-where" id="rsWhereLabel">Location</label>
                <?= interview_room_select('rs-where') ?>
                <input class="form-control" id="rs-where" placeholder="HR office, ground floor" name="interview_where" maxlength="300" autocomplete="off">
              </div>
              <div class="col-12">
                <label class="form-label" for="rs-who">Interviewer</label>
                <select class="form-select" id="rs-who" name="interviewer_id">
                  <option value="">Not assigned yet</option>
                  <?php foreach ($rsPeople as $p0): ?><option value="<?= (int)$p0['id'] ?>"><?= e($p0['name']) ?></option><?php endforeach; ?>
                </select>
              </div>
            </div>
          </div>
          <div class="col-12">
            <label class="form-label" for="rs-reason">Reason <span class="text-body-secondary fw-normal">(optional)</span></label>
            <input class="form-control" id="rs-reason" name="reason" maxlength="300" autocomplete="off" placeholder="For example: applicant asked for a later time">
            <div class="form-text">Saved in the status history. The interviewer is told in their notifications.</div>
          </div>
          <div class="col-12"><div class="alert alert-danger form-msg d-none mb-0" role="alert"></div></div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="bi bi-calendar-check" aria-hidden="true"></i> Save new time</button>
      </div>
    </form>
  </div>
</div>
<script src="<?= url('scripts/reschedule.js') ?>?v=<?= (int)@filemtime(__DIR__ . '/../scripts/reschedule.js') ?>"></script>
