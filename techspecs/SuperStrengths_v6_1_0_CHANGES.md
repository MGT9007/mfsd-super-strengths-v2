# Super Strengths 6.1.0 — student check for the ordering gate (#27)

Bug fix from the Claude Code review of the #27 pacing build.

- The ordering gate (`mfsd-super-strengths.php` ~line 98) only locked accounts whose `mfsd_role` user meta was `student`. No MFSD code writes that meta, so students without it were never locked, and the #27 pacing gate would not have reached this task.
- Now an account counts as a student if it has the WordPress `student` role **or** `mfsd_role = student`. Parents, teachers and admins still pass through.
- Version 6.0.0 → 6.1.0 (header and `MFSD_SS_VERSION`).
