<?php

namespace App\Odoo\Import;

use RuntimeException;

/** The import plan does not fit Odoo 20, or Odoo refused a batch. The message is for the person running the import. */
class ImportProblem extends RuntimeException {}
