<?php
require_once '../config.php';
require 'Calendar.php';
require 'calendarData.php';
require 'adminHomeLogic.php';
session_start();

$companyId = $_SESSION['company'];

$requestedMonth = filter_input(INPUT_GET, 'month', FILTER_VALIDATE_INT);
$requestedYear = filter_input(INPUT_GET, 'year', FILTER_VALIDATE_INT);
$calendarMonth = ($requestedMonth !== false && $requestedMonth !== null && $requestedMonth >= 1 && $requestedMonth <= 12)
    ? $requestedMonth
    : (int) date('n');
$calendarYear = ($requestedYear !== false && $requestedYear !== null && $requestedYear >= 1000 && $requestedYear <= 9999)
    ? $requestedYear
    : (int) date('Y');

$calendarDate = new CalendarDate();
$calendarDate->setDate($calendarYear, $calendarMonth, 1);
$calendar = new Calendar(new CurrentDate(), $calendarDate);
$calendar->setSundayFirst(false);
$calendar->create();
$currentTime = date('h:i A');

$monthStart = $calendarDate->format('Y-m-01');
$monthEnd = $calendarDate->format('Y-m-t');
$calendarData = getCalendarLeaveData($con, $companyId, $monthStart, $monthEnd);
$calendarEvents = $calendarData['events'];
$calendarLeaveTypes = $calendarData['leaveTypes'];

$upcBDay = "SELECT user_id, name, surname, born,
       DATE_ADD(
           born,
           INTERVAL (YEAR(CURDATE()) - YEAR(born)) YEAR
       ) AS next_birthday
FROM users
WHERE company = :company
HAVING next_birthday BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)
ORDER BY next_birthday";

$prep = $con->prepare($upcBDay);
$prep->bindParam(':company', $companyId, PDO::PARAM_INT);
$prep->execute();
$empUpcBDays = $prep->fetchAll();

$upcEAnn = "SELECT user_id, name, surname, started,
       DATE_ADD(
           started,
           INTERVAL (YEAR(CURDATE()) - YEAR(started)) YEAR
       ) AS next_anniversaries
FROM users
WHERE company = :company
HAVING next_anniversaries BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)
ORDER BY next_anniversaries";

$prep = $con->prepare($upcEAnn);
$prep->bindParam(':company', $companyId, PDO::PARAM_INT);
$prep->execute();
$empUpcAnns = $prep->fetchAll();

$leaveChartStart = new DateTimeImmutable('first day of this month');
$leaveChartStart = $leaveChartStart->modify('-11 months');
$leaveChartEnd = new DateTimeImmutable('last day of this month');
$leaveChartStartDate = $leaveChartStart->format('Y-m-d');
$leaveChartEndDate = $leaveChartEnd->format('Y-m-d');

$leaveChartQuery = $con->prepare(
    "SELECT DATE_FORMAT(r.`from`, '%Y-%m') AS leave_month, SUM(r.duration) AS leave_days
     FROM timeoffrequests r
     INNER JOIN users u ON u.user_id = r.User_ID
     WHERE u.company = :company
       AND r.status = 'Approved'
       AND r.`from` BETWEEN :start_date AND :end_date
       AND r.`from` <= CURDATE()
     GROUP BY DATE_FORMAT(r.`from`, '%Y-%m')"
);
$leaveChartQuery->execute([
    ':company' => $companyId,
    ':start_date' => $leaveChartStartDate,
    ':end_date' => $leaveChartEndDate,
]);

$leaveDaysByMonth = [];
foreach ($leaveChartQuery->fetchAll(PDO::FETCH_ASSOC) as $leaveMonth) {
    $leaveDaysByMonth[$leaveMonth['leave_month']] = (float) $leaveMonth['leave_days'];
}

$leaveChartMonths = [];
$leaveChartValues = [];
for ($monthOffset = 0; $monthOffset < 12; $monthOffset++) {
    $month = $leaveChartStart->modify('+' . $monthOffset . ' months');
    $leaveChartMonths[] = $month->format('M');
    $leaveChartValues[] = $leaveDaysByMonth[$month->format('Y-m')] ?? 0;
}

$leaveChartTicks = array_values(array_unique(array_merge([0], $leaveChartValues), SORT_REGULAR));
rsort($leaveChartTicks, SORT_NUMERIC);
$leaveChartMax = max($leaveChartValues);
$leaveChartScaleMax = $leaveChartMax > 0 ? $leaveChartMax : 1;
$leaveChartPlotLeft = 72;
$leaveChartPlotRight = 744;
$leaveChartPlotTop = 24;
$leaveChartPlotBottom = 238;
$leaveChartPointSpacing = ($leaveChartPlotRight - $leaveChartPlotLeft) / (count($leaveChartValues) - 1);
$leaveChartPoints = [];
foreach ($leaveChartValues as $index => $value) {
    $x = $leaveChartPlotLeft + $index * $leaveChartPointSpacing;
    $y = $leaveChartPlotBottom - ($value / $leaveChartScaleMax) * ($leaveChartPlotBottom - $leaveChartPlotTop);
    $leaveChartPoints[] = round($x, 2) . ',' . round($y, 2);
}
$formatLeaveDays = static function ($days) {
    return rtrim(rtrim(number_format($days, 2, '.', ''), '0'), '.');
};

$employeesAwayQuery = $con->prepare(
    "SELECT u.name, u.surname, r.leave_type, r.duration
     FROM timeoffrequests r
     INNER JOIN users u ON u.user_id = r.User_ID
     WHERE u.company = :company
       AND r.status = 'Approved'
       AND r.`from` <= CURDATE()
       AND r.`to` >= CURDATE()
     ORDER BY u.name, u.surname, r.`from`"
);
$employeesAwayQuery->execute([':company' => $companyId]);
$employeesAway = $employeesAwayQuery->fetchAll(PDO::FETCH_ASSOC);

$smtp = $con->prepare("SELECT COUNT(*) FROM users WHERE company = :company");
$smtp->execute([':company' => $companyId]);
$employeeCount = (int)$smtp->fetchColumn();

$employeeMixQuery = $con->prepare(
    "SELECT CASE
                WHEN LOWER(TRIM(gender)) IN ('male', 'm') THEN 'Male'
                WHEN LOWER(TRIM(gender)) IN ('female', 'f', 'fmale') THEN 'Female'
                ELSE 'Not specified'
            END AS label,
            COUNT(*) AS employee_count
     FROM users
     WHERE company = :company
     GROUP BY label
     ORDER BY FIELD(label, 'Male', 'Female', 'Not specified')"
);
$employeeMixQuery->execute([':company' => $companyId]);
$employeeMix = $employeeMixQuery->fetchAll(PDO::FETCH_ASSOC);

$departmentMixQuery = $con->prepare(
    "SELECT COALESCE(NULLIF(TRIM(d.departament_name), ''), 'Unassigned') AS label,
            COUNT(*) AS employee_count
     FROM users u
     LEFT JOIN departament d
       ON d.departament_id = u.Departament_ID
      AND d.company_id = u.company
     WHERE u.company = :company
     GROUP BY label
     ORDER BY label"
);
$departmentMixQuery->execute([':company' => $companyId]);
$departmentMix = $departmentMixQuery->fetchAll(PDO::FETCH_ASSOC);

$employmentStatusQuery = $con->prepare(
    "SELECT COALESCE(NULLIF(TRIM(status), ''), 'Not specified') AS label,
            COUNT(*) AS employee_count
     FROM users
     WHERE company = :company
     GROUP BY label
     ORDER BY label"
);
$employmentStatusQuery->execute([':company' => $companyId]);
$employmentStatuses = $employmentStatusQuery->fetchAll(PDO::FETCH_ASSOC);

function renderDashboardDonut($chartId, $title, $rows, $colors)
{
    $total = array_sum(array_map(static function ($row) {
        return (int)$row['employee_count'];
    }, $rows));
    $circumference = 2 * M_PI * 38;
    $offset = 0;
    $visibleRows = array_values(array_filter($rows, static function ($row) {
        return (int)$row['employee_count'] > 0;
    }));
    $segmentCount = count($visibleRows);
    $gapSize = $segmentCount > 1 ? 2 : 0;
    $availableCircumference = $circumference - ($gapSize * $segmentCount);
    $escapedTitle = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');

    echo '<div class="employee-donut">';
    echo '<svg viewBox="0 0 100 100" role="img" aria-labelledby="' . $chartId . '-title ' . $chartId . '-description">';
    echo '<title id="' . $chartId . '-title">' . $escapedTitle . '</title>';
    echo '<desc id="' . $chartId . '-description">Hover over a segment to see its employee count.</desc>';
    echo '<circle class="employee-donut-track" cx="50" cy="50" r="38"></circle>';
    echo '<g transform="rotate(-90 50 50)">';

    foreach ($visibleRows as $index => $row) {
        $label = (string)$row['label'];
        $count = (int)$row['employee_count'];

        if ($count > 0 && $total > 0) {
            $segmentLength = $availableCircumference * ($count / $total);
            $remainingLength = $circumference - $segmentLength;
            $tooltip = sprintf(
                '%s: %d %s',
                $label,
                $count,
                $count === 1 ? 'employee' : 'employees'
            );
            echo '<circle class="employee-donut-segment" cx="50" cy="50" r="38" stroke="' . $colors[$index % count($colors)] . '"';
            echo ' stroke-dasharray="' . number_format($segmentLength, 3, '.', '') . ' ' . number_format($remainingLength, 3, '.', '') . '"';
            echo ' stroke-dashoffset="-' . number_format($offset, 3, '.', '') . '">';
            echo '<title>' . htmlspecialchars($tooltip, ENT_QUOTES, 'UTF-8') . '</title>';
            echo '</circle>';
            $offset += $segmentLength + $gapSize;
        }
    }

    echo '</g></svg>';
    echo '<h3>' . $escapedTitle . '</h3>';
    echo '</div>';
}

?>

<head>
    <script src="https://kit.fontawesome.com/3d560ffcbd.js" crossorigin="anonymous"></script>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.1/dist/css/bootstrap.min.css" rel="stylesheet"
        integrity="sha384-4bw+/aepP/YC94hEpVNVgiZdgIC5+VKNBQNGCHeKRQN+PtmoHDEXuppvnDJzQIu9" crossorigin="anonymous">
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.1/dist/js/bootstrap.bundle.min.js"
        integrity="sha384-HwwvtgBNo3bZJJLYd8oVXjrBZt8cqVSpeBNS5n7C8IVInixGAoxmnlMuBnhbgrkm"
        crossorigin="anonymous"></script>
    <script src="https://cdn.jsdelivr.net/npm/@popperjs/core@2.11.8/dist/umd/popper.min.js"
        integrity="sha384-I7E8VVD/ismYTF4hNIPjVp/Zjvgyol6VFvRkX/vR+Vc4jQkC+hVqc2pM8ODewa9r"
        crossorigin="anonymous"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.1/dist/js/bootstrap.min.js"
        integrity="sha384-Rx+T1VzGupg4BHQYs2gCW9It+akI2MM/mndMCy36UVfodzcJcF0GGLxZIzObiEfa"
        crossorigin="anonymous"></script>
    <script src="../js/adminHome.js"></script>
    <script src="../js/calendar.js"></script>
    <link rel="stylesheet" href="../css/homeAdmin.css">
    <link rel="stylesheet" href="../css/calendar.css">
</head>

<body>
    <div>
        <?php include '../template/adminSidebar.php' ?>

    </div>
    <div id="main">
        <?php include '../template/navbar.php' ?>
        <div class="name">
            <?php echo "<h2>" . $_SESSION['company_name'] . "</h2>"; ?>
        </div>
        <div class="shortcuts">
            <div class="shortcutsHead">
                <h4>
                    <i class="fa-solid fa-star"></i>
                    Shortcuts
                </h4>
            </div>
            <div class="shortcutsBody">
                <div class="shortcutsBodyElements">
                    <img src="../images/request_leave5.png" alt="" width="48px" height="48px">
                    <h3><a href="newrequest.php">Add an Employee</a></h3>
                </div>
                <div class="shortcutsBodyElements">
                    <img src="../images/company_directory.png" alt="" width="48px" height="48px">
                    <h3><a href="directory.php">View All Employee</a></h3>
                </div>
                <div class="shortcutsBodyElements">
                    <img src="../images/employee_profile.png" alt="" width="48px" height="48px">
                    <h3><a href="myprofile.php">Update Leave Balances</a></h3>
                </div>
                <div class="shortcutsBodyElements">
                    <img src="../images/fill_checklist.png" alt="" width="48px" height="48px">
                    <h3><a href="checklist.php">Add an Admin Manager</a></h3>
                </div>



            </div>

        </div>
        <div class="thirdContainer">
            <div class="leftDiv">
                <div class="upcomingBD">
                    <div class="upcomingBDHead">
                        <h5>
                            <i class="fa-solid fa-cake-candles"></i>
                            Upcoming Birthdays
                        </h5>
                    </div>
                    <div class="upcomingBDBody">
                        <div class="upcomingBDContent">
                            <div class="BDlist">
                                <?php if ($empUpcBDays == null) { ?>
                                    <p> There is no upcoming birthdays</p>
                                <?php } else { ?>

                                    <?php foreach ($empUpcBDays as $empUpcBDay): ?>
                                        <div class="userBD">
                                            <i class="fa-solid fa-cake-candles"></i>
                                            <p>
                                                <?= $empUpcBDay['name'] ?>
                                                <?= $empUpcBDay['surname'] ?>
                                            </p>
                                            <strong>
                                                <?= $empUpcBDay['next_birthday'] ?>
                                            </strong>
                                        </div>
                                    <?php endforeach ?>
                                <?php } ?>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="toDoList">
                    <div class="toDoListHead">
                        <h5>
                            <i class="fa-regular fa-square-check"></i>
                            To Do List
                        </h5>
                    </div>
                    <div class="toDoListBody">
                        <div class="toDoListContent">
                            <div class="toDoList-list" id="todoList">


                            </div>
                            <div class="add-todo">
                                <input type="text" name="todo" id="todoInput" placeholder="Enter a to do task...">
                                <div class="todo-dropdown">
                                    <button class="add-todo-btn" id="addTodoBtn">Add</button>
                                    <button class="addTodoDropdownBtn" onclick="diffToDoFunction()">
                                        &#9660;
                                    </button>
                                    <div id="myToDoDropdown" class="todoDropdownContent">
                                        <button class="priority-option" data-priority="high">
                                            <i class="fa-solid fa-check" style="color: #e00b0b;"></i> Add High Priority
                                        </button>

                                        <button class="priority-option" data-priority="normal">
                                            <i class="fa-solid fa-check" style="color: #000000;"></i> Add Normal
                                            Priority
                                        </button>

                                        <button class="priority-option" data-priority="low">
                                            <i class="fa-solid fa-check" style="color: #cccccc;"></i> Add Low Priority
                                        </button>
                                    </div>
                                </div>
                            </div>

                        </div>
                    </div>
                </div>

                <div class="upcomingAnn">
                    <div class="upcomingAnnHead">
                        <h5>
                            <i class="fa-regular fa-calendar-check"></i>
                            Upcoming Work Anniversaries
                        </h5>
                    </div>
                    <div class="upcomingAnnBody">
                        <div class="upcomingAnnContent">
                            <div class="Annlist">
                                <?php if ($empUpcAnns == null) { ?>
                                    <p> There is no employee work anniversaries coming up soon.</p>
                                <?php } else { ?>

                                    <?php foreach ($empUpcAnns as $empUpcAnn): ?>
                                        <div class="userAnn">
                                            <i class="fa-regular fa-calendar-check"></i>
                                            <p>
                                                <?= $empUpcAnn['name'] ?>
                                                <?= $empUpcAnn['surname'] ?>
                                            </p>
                                            <strong>
                                                <?= $empUpcAnn['next_anniversaries'] ?>
                                            </strong>
                                        </div>
                                    <?php endforeach ?>
                                <?php } ?>
                            </div>
                        </div>
                    </div>
                </div>
                <div>
                </div>
                <div class="clocks">
                    <div class="clock1">
                        <div class="clock1-1">
                            <a href="">Main Office</a>
                        </div>
                        <div class="clock1-2">
                            <i class="fa-regular fa-clock  fa-2xl" style="color: #3772d7;"></i>
                            <?php echo '<h2>' . $currentTime . '</h2>' ?>
                        </div>
                    </div>
                    <div class="clock2">
                        <div class="clock2-1">
                            <a href="">Production Office</a>
                        </div>
                        <div class="clock2-2">
                            <i class="fa-regular fa-clock fa-2xl" style="color: #3772d7;"></i>
                            <?php echo '<h2>' . $currentTime . '</h2>' ?>
                        </div>
                    </div>
                </div>
            </div>
            <div class="midDiv">
                <div class="Calendar">
                    <div class="calendarHead">
                        <h5>
                            <img src="../images/calendar.png" alt="" height="24px" width="24px">
                            Calendar
                        </h5>
                    </div>
                    <p class="calendar-error" role="alert" hidden></p>
                    <div class="calendarBody">
                        <div class="currentDate" data-month="<?= $calendarMonth ?>" data-year="<?= $calendarYear ?>">
                            <h5><?= htmlspecialchars($calendar->getCalendarMonth() . ' ' . $calendarDate->getYear(), ENT_QUOTES, 'UTF-8') ?>
                            </h5>
                            <div class="calendarControls">
                                <button type="button" class="calendar-today">
                                    today
                                </button>
                                <button type="button" class="bck back" aria-label="Previous month">
                                    &lt;
                                </button>
                                <button type="button" class="forward" aria-label="Next month">
                                    &gt;
                                </button>
                            </div>
                        </div>
                        <div class="calendarTableDiv">
                            <table class="calendarTable">
                                <thead>
                                    <tr>
                                        <?php foreach ($calendar->getDayLabels() as $dayLabel): ?>
                                            <th scope="col"><?= htmlspecialchars($dayLabel, ENT_QUOTES, 'UTF-8') ?></th>
                                        <?php endforeach; ?>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($calendar->getWeeks() as $week): ?>
                                        <tr>
                                            <?php foreach ($week as $day): ?>
                                                <?php
                                                $dayDate = $day['currentMonth']
                                                    ? sprintf('%04d-%02d-%02d', $calendarYear, $calendarMonth, $day['dayNumber'])
                                                    : null;
                                                $isToday = $day['currentMonth'] && $calendar->isCurrentDate($day['dayNumber']);
                                                ?>
                                                <td
                                                    class="<?= $day['currentMonth'] ? 'calendar-current-month' : 'calendar-other-month' ?>">
                                                    <span class="calendar-date<?= $isToday ? ' is-today' : '' ?>">
                                                        <?= $day['dayNumber'] ?>
                                                    </span>
                                                    <?php if ($dayDate !== null && !empty($calendarEvents[$dayDate])): ?>
                                                        <div class="calendar-events">
                                                            <?php foreach ($calendarEvents[$dayDate] as $event): ?>
                                                                <div class="leave-event"
                                                                    style="background-color: <?= htmlspecialchars($event['color'], ENT_QUOTES, 'UTF-8') ?>"
                                                                    title="<?= htmlspecialchars($event['leaveType'], ENT_QUOTES, 'UTF-8') ?>">
                                                                    <strong><?= htmlspecialchars($event['name'], ENT_QUOTES, 'UTF-8') ?></strong>
                                                                </div>
                                                            <?php endforeach; ?>
                                                        </div>
                                                    <?php endif; ?>
                                                </td>
                                            <?php endforeach; ?>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <div class="legendGuide">
                            <p>Legend:</p>
                            <div class="legendColor">
                                <?php if (!$calendarLeaveTypes): ?>
                                    <p>No leave types configured.</p>
                                <?php else: ?>
                                    <?php foreach ($calendarLeaveTypes as $leaveType): ?>
                                        <div class="legend"
                                            style="background-color: <?= htmlspecialchars($leaveType['color'], ENT_QUOTES, 'UTF-8') ?>">
                                        </div>
                                        <p><?= htmlspecialchars($leaveType['name'], ENT_QUOTES, 'UTF-8') ?></p>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="TimeOffHistory">
                    <div class="TimeOffHistoryHead">
                        <h5>
                            <i class="fa-solid fa-chart-line"></i>
                            Approved Leave Days
                        </h5>
                    </div>
                    <div class="TimeOffHistoryBody">
                        <div class="leave-history-chart">
                            <svg viewBox="0 0 780 290" role="img"
                                aria-label="Approved leave days by month for the last twelve months">
                                <title>Approved leave days by month</title>
                                <desc>Monthly totals for the last twelve months, grouped by the leave start month.</desc>
                                <?php foreach ($leaveChartTicks as $tick): ?>
                                    <?php
                                    $tickY = $leaveChartPlotBottom - ($tick / $leaveChartScaleMax) * ($leaveChartPlotBottom - $leaveChartPlotTop);
                                    ?>
                                    <line x1="<?= $leaveChartPlotLeft ?>" y1="<?= round($tickY, 2) ?>"
                                        x2="<?= $leaveChartPlotRight ?>" y2="<?= round($tickY, 2) ?>"
                                        class="leave-chart-gridline" />
                                    <text x="60" y="<?= round($tickY + 4, 2) ?>" text-anchor="end"
                                        class="leave-chart-axis-label">
                                        <?= htmlspecialchars($formatLeaveDays($tick), ENT_QUOTES, 'UTF-8') ?>
                                    </text>
                                <?php endforeach; ?>
                                <polyline points="<?= htmlspecialchars(implode(' ', $leaveChartPoints), ENT_QUOTES, 'UTF-8') ?>"
                                    class="leave-chart-line" />
                                <?php foreach ($leaveChartValues as $index => $value): ?>
                                    <?php
                                    $x = $leaveChartPlotLeft + $index * $leaveChartPointSpacing;
                                    $y = $leaveChartPlotBottom - ($value / $leaveChartScaleMax) * ($leaveChartPlotBottom - $leaveChartPlotTop);
                                    ?>
                                    <circle cx="<?= round($x, 2) ?>" cy="<?= round($y, 2) ?>" r="3.5"
                                        class="leave-chart-point">
                                        <title><?= htmlspecialchars($leaveChartMonths[$index] . ': ' . $formatLeaveDays($value) . ' days', ENT_QUOTES, 'UTF-8') ?></title>
                                    </circle>
                                    <text x="<?= round($x, 2) ?>" y="266" text-anchor="middle" class="leave-chart-month-label">
                                        <?= htmlspecialchars($leaveChartMonths[$index], ENT_QUOTES, 'UTF-8') ?>
                                    </text>
                                <?php endforeach; ?>
                            </svg>
                        </div>
                    </div>
                </div>
                <div class="EmployeesAway">
                    <div class="EmployeesAwayHead">
                        <h5>
                            <img src="../images/away.png" alt="" height="24px" width="24px">
                            Employees Away
                        </h5>
                    </div>
                    <div class="EmployeesAwayBody">
                        <table class="EmployeesAwayTable">
                            <thead>
                                <tr>
                                    <td>Name</td>
                                    <td>Leave Type</td>
                                    <td>Days</td>
                                    
                                </tr>
                            </thead>
                            <tbody>
                                <?php if ($employeesAway): ?>
                                    <?php foreach ($employeesAway as $employeeAway): ?>
                                        <tr>
                                            <td><?= htmlspecialchars($employeeAway['name'] . ' ' . $employeeAway['surname'], ENT_QUOTES, 'UTF-8') ?></td>
                                            <td><?= htmlspecialchars($employeeAway['leave_type'], ENT_QUOTES, 'UTF-8') ?></td>
                                            <td><?= htmlspecialchars($formatLeaveDays($employeeAway['duration']), ENT_QUOTES, 'UTF-8') ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="3">No employees on leave today</td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <div class="rightDiv">
                <div class="empcharts">
                    <div class="charts">
                        <?php renderDashboardDonut('employee-mix', 'Employee Mix', $employeeMix, ['#3772d7', '#f17b9a', '#a8b1bd']); ?>
                        <?php renderDashboardDonut('department-mix', 'Departments', $departmentMix, ['#3772d7', '#42a5a0', '#f3a64a', '#8f78cf', '#f17b9a', '#7ca85a', '#e16b58']); ?>
                        <?php renderDashboardDonut('employment-status', 'Employment Status', $employmentStatuses, ['#3772d7', '#42a5a0', '#f3a64a', '#8f78cf', '#f17b9a', '#7ca85a', '#e16b58']); ?>
                    </div>
                </div>
                <div class="empcount">
                    <div class="empcounter">
                        <h3>Employee Count</h3>
                        <h1><?= htmlspecialchars($employeeCount) ?></h1>  
                        <p>Active (non terminated) Employees</p>                     
                    </div>
                </div>
            </div>

        </div>
        <?php include '../template/footer.php'; ?>
    </div>
</body>

</html>