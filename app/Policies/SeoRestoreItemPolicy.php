<?php

namespace App\Policies;

/** The restore report is written by the restore job only. */
class SeoRestoreItemPolicy extends ReadOnlyPolicy {}
