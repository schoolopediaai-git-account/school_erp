<?php

namespace App\Services\Payroll;

use App\Exceptions\DomainRefusal;

/**
 * StaffCompanyService refused the "Salary booked in" choice on the staff
 * form - kept apart from the salary's own refusals so the form puts the
 * message beside the right field.
 */
class SalaryCompanyRefused extends DomainRefusal {}
