<?php
/**
 * FinSmart - Reusable Savings Goals Handler & UI Module
 * Uses existing savings_goals, accounts, and notifications tables without altering account balances.
 */

declare(strict_types=1);

/**
 * Process POST actions for customer savings goals (create, edit, add_savings, delete).
 */
function handle_savings_goals_post(PDO $pdo, array $user, string $redirectTarget): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }

    $action = (string)($_POST['action'] ?? '');
    if (!in_array($action, ['create_goal', 'edit_goal', 'add_savings', 'delete_goal'], true)) {
        return;
    }

    require_csrf();

    if ($action === 'create_goal') {
        $goalName   = trim((string)($_POST['goal_name'] ?? ''));
        $accountId  = (int)($_POST['account_id'] ?? 0);
        $targetAmt  = round((float)($_POST['target_amount'] ?? 0), 2);
        $targetDate = trim((string)($_POST['target_date'] ?? ''));

        $accCheck = $pdo->prepare("SELECT id FROM accounts WHERE id = ? AND user_id = ? AND approval_status = 'approved' LIMIT 1");
        $accCheck->execute([$accountId, $user['id']]);

        if (mb_strlen($goalName) < 2 || $targetAmt <= 0 || $targetAmt > 100000000 || !$accCheck->fetch()) {
            set_flash('danger', 'Please provide a goal name (min 2 chars), valid approved account, and positive target amount.');
        } elseif ($targetDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $targetDate)) {
            set_flash('danger', 'Please provide a valid target date.');
        } else {
            $pdo->prepare(
                'INSERT INTO savings_goals (user_id, account_id, goal_name, target_amount, current_amount, target_date, status)
                 VALUES (?, ?, ?, ?, 0.00, ?, ?)'
            )->execute([
                $user['id'],
                $accountId,
                mb_substr($goalName, 0, 120),
                $targetAmt,
                $targetDate !== '' ? $targetDate : null,
                'active',
            ]);
            log_audit($pdo, (int)$user['id'], 'GOAL_CREATED', "Created savings goal '{$goalName}' target " . format_bdt($targetAmt));
            set_flash('success', "Savings goal '{$goalName}' created with target " . format_bdt($targetAmt) . '.');
        }
        redirect($redirectTarget);

    } elseif ($action === 'edit_goal') {
        $goalId     = (int)($_POST['goal_id'] ?? 0);
        $goalName   = trim((string)($_POST['goal_name'] ?? ''));
        $accountId  = (int)($_POST['account_id'] ?? 0);
        $targetAmt  = round((float)($_POST['target_amount'] ?? 0), 2);
        $targetDate = trim((string)($_POST['target_date'] ?? ''));

        $gStmt = $pdo->prepare('SELECT * FROM savings_goals WHERE id = ? AND user_id = ? LIMIT 1');
        $gStmt->execute([$goalId, $user['id']]);
        $goal = $gStmt->fetch();

        $accCheck = $pdo->prepare("SELECT id FROM accounts WHERE id = ? AND user_id = ? AND approval_status = 'approved' LIMIT 1");
        $accCheck->execute([$accountId, $user['id']]);

        if (!$goal) {
            set_flash('danger', 'Savings goal not found or unauthorized.');
        } elseif (mb_strlen($goalName) < 2 || $targetAmt <= 0 || $targetAmt > 100000000 || !$accCheck->fetch()) {
            set_flash('danger', 'Please provide valid goal details and a positive target amount.');
        } elseif ($targetDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $targetDate)) {
            set_flash('danger', 'Invalid target date format.');
        } else {
            $currentAmt = (float)$goal['current_amount'];
            $newStatus  = $currentAmt >= $targetAmt ? 'completed' : 'active';

            $pdo->prepare(
                'UPDATE savings_goals
                 SET goal_name = ?, account_id = ?, target_amount = ?, target_date = ?, status = ?
                 WHERE id = ? AND user_id = ?'
            )->execute([
                mb_substr($goalName, 0, 120),
                $accountId,
                $targetAmt,
                $targetDate !== '' ? $targetDate : null,
                $newStatus,
                $goalId,
                $user['id'],
            ]);
            log_audit($pdo, (int)$user['id'], 'GOAL_UPDATED', "Updated savings goal #{$goalId} ('{$goalName}')");
            set_flash('success', "Savings goal '{$goalName}' updated.");
        }
        redirect($redirectTarget);

    } elseif ($action === 'add_savings') {
        $goalId    = (int)($_POST['goal_id'] ?? 0);
        $addAmount = round((float)($_POST['amount'] ?? 0), 2);

        if ($goalId <= 0 || $addAmount <= 0 || $addAmount > 100000000) {
            set_flash('danger', 'Please enter a valid positive savings amount.');
            redirect($redirectTarget);
        }

        try {
            $pdo->beginTransaction();

            $gStmt = $pdo->prepare('SELECT * FROM savings_goals WHERE id = ? AND user_id = ? FOR UPDATE');
            $gStmt->execute([$goalId, $user['id']]);
            $goal = $gStmt->fetch();

            if (!$goal) {
                throw new RuntimeException('Savings goal not found or unauthorized.');
            }

            $newCurrent = round((float)$goal['current_amount'] + $addAmount, 2);
            $targetAmt  = round((float)$goal['target_amount'], 2);
            $newStatus  = $newCurrent >= $targetAmt ? 'completed' : 'active';

            $pdo->prepare(
                'UPDATE savings_goals SET current_amount = ?, status = ? WHERE id = ? AND user_id = ?'
            )->execute([$newCurrent, $newStatus, $goalId, $user['id']]);

            create_notification(
                $pdo,
                (int)$user['id'],
                $newStatus === 'completed' ? 'Savings Goal Completed!' : 'Savings Added to Goal',
                'Added ' . format_bdt($addAmount) . " to '{$goal['goal_name']}'. Saved: " . format_bdt($newCurrent) . ' / ' . format_bdt($targetAmt) . '.',
                'success'
            );
            log_audit($pdo, (int)$user['id'], 'GOAL_SAVINGS_ADDED', "Added " . format_bdt($addAmount) . " to goal #{$goalId}");

            $pdo->commit();
            set_flash(
                'success',
                ($newStatus === 'completed' ? 'Goal reached! ' : '') . 'Added ' . format_bdt($addAmount) . " toward '{$goal['goal_name']}'."
            );
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            set_flash('danger', $e->getMessage());
        }
        redirect($redirectTarget);

    } elseif ($action === 'delete_goal') {
        $goalId = (int)($_POST['goal_id'] ?? 0);
        $del = $pdo->prepare('DELETE FROM savings_goals WHERE id = ? AND user_id = ?');
        $del->execute([$goalId, $user['id']]);
        if ($del->rowCount() > 0) {
            log_audit($pdo, (int)$user['id'], 'GOAL_DELETED', "Deleted savings goal #{$goalId}");
            set_flash('info', 'Savings goal deleted.');
        } else {
            set_flash('warning', 'Savings goal not found.');
        }
        redirect($redirectTarget);
    }
}

/**
 * Render the complete Savings Goals management UI for the logged-in customer.
 */
function render_savings_goals_section(array $goals, array $accounts, string $formActionUrl): void
{
    $totalGoals     = count($goals);
    $completedGoals = array_values(array_filter($goals, static fn(array $g): bool => $g['status'] === 'completed' || (float)$g['current_amount'] >= (float)$g['target_amount']));
    $activeGoals    = array_values(array_filter($goals, static fn(array $g): bool => $g['status'] !== 'completed' && (float)$g['current_amount'] < (float)$g['target_amount']));
    $totalSaved     = array_reduce($goals, static fn(float $sum, array $g): float => $sum + (float)$g['current_amount'], 0.0);
    ?>
    <!-- Summary KPI Strip -->
    <div id="goalsSectionRoot" data-form-action="<?= e($formActionUrl) ?>">
    <div class="row g-3 mb-4">
        <div class="col-6 col-md-3">
            <div class="card border-0 shadow-sm rounded-4 p-3 h-100">
                <div class="small text-muted">Total Goals</div>
                <div class="h4 fw-bold text-dark mb-0" id="goalsTotalCount"><?= $totalGoals ?></div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="card border-0 shadow-sm rounded-4 p-3 h-100">
                <div class="small text-muted">Active Goals</div>
                <div class="h4 fw-bold text-primary mb-0" id="goalsActiveCount"><?= count($activeGoals) ?></div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="card border-0 shadow-sm rounded-4 p-3 h-100">
                <div class="small text-muted">Completed Goals</div>
                <div class="h4 fw-bold text-success mb-0" id="goalsCompletedCount"><?= count($completedGoals) ?></div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="card border-0 shadow-sm rounded-4 p-3 h-100">
                <div class="small text-muted">Total Saved</div>
                <div class="h4 fw-bold text-dark mb-0" id="goalsTotalSaved"><?= e(format_bdt($totalSaved)) ?></div>
            </div>
        </div>
    </div>

    <div id="goalsApiFeedback" class="d-none mb-3" role="alert"></div>

    <div id="goals" class="row g-4">
        <div class="col-lg-8">
            <div class="card border-0 shadow-sm rounded-4 p-4 mb-4">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h5 class="fw-bold mb-0">My Savings Goals</h5>
                    <span class="badge bg-primary-subtle text-primary rounded-pill px-3" id="goalsCountPill"><?= $totalGoals ?> goal(s)</span>
                </div>

                <div id="goalsCardsWrapper">
                <?php if (empty($goals)): ?>
                    <div class="text-center text-muted py-5 small" id="goalsEmptyState">
                        <i class="bi bi-piggy-bank fs-1 opacity-50 d-block mb-2"></i>
                        No savings goals yet. Create your first goal using the form on the right.
                    </div>
                <?php else: ?>
                    <div class="row g-3" id="goalsCardsGrid">
                        <?php foreach ($goals as $g): ?>
                            <?php
                            $targetAmt    = round((float)$g['target_amount'], 2);
                            $savedAmt     = round((float)$g['current_amount'], 2);
                            $remainingAmt = max(0.00, round($targetAmt - $savedAmt, 2));
                            $pct          = $targetAmt > 0 ? min(100.0, round(($savedAmt / $targetAmt) * 100, 1)) : 0.0;
                            $isCompleted  = ($g['status'] === 'completed' || $savedAmt >= $targetAmt);
                            ?>
                            <div class="col-md-6" data-goal-card-id="<?= (int)$g['id'] ?>">
                                <div class="p-3 rounded-4 border <?= $isCompleted ? 'border-success bg-success-subtle bg-opacity-10' : 'bg-light' ?> h-100 d-flex flex-column justify-content-between">
                                    <div>
                                        <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                                            <div>
                                                <h6 class="fw-bold text-dark mb-0"><?= e($g['goal_name']) ?></h6>
                                                <div class="text-muted" style="font-size: 0.75rem;">
                                                    Account: <span class="font-mono"><?= e($g['account_number']) ?></span>
                                                    <?php if (!empty($g['target_date'])): ?>
                                                        &bull; Due <?= e(date('M d, Y', strtotime($g['target_date']))) ?>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                            <?= status_badge($isCompleted ? 'completed' : $g['status']) ?>
                                        </div>

                                        <div class="d-flex justify-content-between align-items-center small mt-2 mb-1">
                                            <span class="text-muted">Progress</span>
                                            <span class="fw-bold <?= $isCompleted ? 'text-success' : 'text-primary' ?>"><?= number_format($pct, 1) ?>%</span>
                                        </div>
                                        <div class="progress mb-3" style="height: 10px;">
                                            <div class="progress-bar <?= $isCompleted ? 'bg-success' : 'bg-primary' ?> rounded-pill"
                                                 role="progressbar"
                                                 style="width: <?= $pct ?>%"
                                                 aria-valuenow="<?= $pct ?>"
                                                 aria-valuemin="0"
                                                 aria-valuemax="100"></div>
                                        </div>

                                        <div class="row g-2 small text-center bg-white rounded-3 border p-2 mb-3">
                                            <div class="col-4">
                                                <div class="text-muted" style="font-size: 0.7rem;">Target</div>
                                                <div class="fw-bold text-dark"><?= e(format_bdt($targetAmt)) ?></div>
                                            </div>
                                            <div class="col-4 border-start">
                                                <div class="text-muted" style="font-size: 0.7rem;">Saved</div>
                                                <div class="fw-bold text-success"><?= e(format_bdt($savedAmt)) ?></div>
                                            </div>
                                            <div class="col-4 border-start">
                                                <div class="text-muted" style="font-size: 0.7rem;">Remaining</div>
                                                <div class="fw-bold <?= $remainingAmt <= 0 ? 'text-success' : 'text-danger' ?>"><?= e(format_bdt($remainingAmt)) ?></div>
                                            </div>
                                        </div>
                                    </div>

                                    <div>
                                        <form method="POST" action="<?= e($formActionUrl) ?>" class="mb-2 goal-add-savings-form">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="add_savings">
                                            <input type="hidden" name="goal_id" value="<?= (int)$g['id'] ?>">
                                            <div class="input-group input-group-sm">
                                                <span class="input-group-text bg-white">BDT</span>
                                                <input type="number" name="amount" class="form-control" min="0.01" max="100000000" step="0.01" placeholder="Add savings" required>
                                                <button type="submit" class="btn <?= $isCompleted ? 'btn-outline-success' : 'btn-success' ?> fw-semibold">Add Savings</button>
                                            </div>
                                        </form>

                                        <div class="d-flex justify-content-between align-items-center pt-2 border-top">
                                            <button type="button"
                                                    class="btn btn-link btn-sm text-primary p-0 text-decoration-none btn-edit-goal"
                                                    data-goal-id="<?= (int)$g['id'] ?>"
                                                    data-goal-name="<?= e($g['goal_name']) ?>"
                                                    data-account-id="<?= (int)$g['account_id'] ?>"
                                                    data-target-amount="<?= e(number_format($targetAmt, 2, '.', '')) ?>"
                                                    data-target-date="<?= e((string)($g['target_date'] ?? '')) ?>">
                                                <i class="bi bi-pencil-square me-1"></i>Edit Goal
                                            </button>

                                            <form method="POST" action="<?= e($formActionUrl) ?>" class="m-0 needs-confirm goal-delete-form" data-confirm="Delete savings goal '<?= e($g['goal_name']) ?>'?">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="delete_goal">
                                                <input type="hidden" name="goal_id" value="<?= (int)$g['id'] ?>">
                                                <button type="submit" class="btn btn-link btn-sm text-danger p-0 text-decoration-none">
                                                    <i class="bi bi-trash me-1"></i>Delete
                                                </button>
                                            </form>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                </div>
            </div>

            <div id="completedGoalsWrapper">
            <?php if (!empty($completedGoals)): ?>
                <div class="card border-success border-opacity-50 shadow-sm rounded-4 p-4" id="completedGoalsSection">
                    <h6 class="fw-bold text-success mb-3"><i class="bi bi-trophy-fill me-2"></i>Completed Savings Goals (<?= count($completedGoals) ?>)</h6>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0 small">
                            <thead class="table-light text-muted text-uppercase">
                                <tr>
                                    <th>Goal</th>
                                    <th>Target</th>
                                    <th>Saved</th>
                                    <th>Progress</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($completedGoals as $cg): ?>
                                    <tr>
                                        <td class="fw-semibold text-dark"><?= e($cg['goal_name']) ?></td>
                                        <td><?= e(format_bdt($cg['target_amount'])) ?></td>
                                        <td class="text-success fw-bold"><?= e(format_bdt($cg['current_amount'])) ?></td>
                                        <td>100.0%</td>
                                        <td><?= status_badge('completed') ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>
            </div>
        </div>

        <!-- Create New Savings Goal Form -->
        <div class="col-lg-4">
            <div class="card border-0 shadow-sm rounded-4 p-4">
                <h5 class="fw-bold mb-1">Create Savings Goal</h5>
                <p class="text-muted small mb-3">Set a financial milestone and track progress in BDT.</p>
                <?php if (empty($accounts)): ?>
                    <div class="alert alert-warning border-0 small mb-0">You need an approved active account before creating a savings goal.</div>
                <?php else: ?>
                    <form method="POST" action="<?= e($formActionUrl) ?>" id="createGoalForm">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="create_goal">
                        <div class="mb-3">
                            <label for="goal_name" class="form-label small fw-semibold">Goal Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="goal_name" name="goal_name" maxlength="120" placeholder="e.g. Emergency Fund" required>
                        </div>
                        <div class="mb-3">
                            <label for="goal_account_id" class="form-label small fw-semibold">Linked Account <span class="text-danger">*</span></label>
                            <select class="form-select" id="goal_account_id" name="account_id" required>
                                <?php foreach ($accounts as $acc): ?>
                                    <option value="<?= (int)$acc['id'] ?>"><?= e(ucfirst($acc['account_type'])) ?> (<?= e($acc['account_number']) ?>)</option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label for="goal_target_amount" class="form-label small fw-semibold">Target Amount (BDT) <span class="text-danger">*</span></label>
                            <input type="number" class="form-control" id="goal_target_amount" name="target_amount" min="1" max="100000000" step="0.01" placeholder="5000.00" required>
                        </div>
                        <div class="mb-4">
                            <label for="goal_target_date" class="form-label small fw-semibold">Target Date</label>
                            <input type="date" class="form-control" id="goal_target_date" name="target_date" min="<?= date('Y-m-d') ?>">
                        </div>
                        <button type="submit" class="btn btn-primary w-100 rounded-pill fw-semibold">
                            <i class="bi bi-plus-circle me-1"></i> Create Goal
                        </button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Edit Goal Modal -->
    <div class="modal fade" id="editGoalModal" tabindex="-1" aria-labelledby="editGoalModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form method="POST" action="<?= e($formActionUrl) ?>" id="editGoalForm" class="modal-content border-0 shadow-lg rounded-4">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="edit_goal">
                <input type="hidden" name="goal_id" id="editGoalId">
                <div class="modal-header border-bottom">
                    <h5 class="modal-title fw-bold" id="editGoalModalLabel">Edit Savings Goal</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Goal Name</label>
                        <input type="text" class="form-control" name="goal_name" id="editGoalName" maxlength="120" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Linked Account</label>
                        <select class="form-select" name="account_id" id="editGoalAccountId" required>
                            <?php foreach ($accounts as $acc): ?>
                                <option value="<?= (int)$acc['id'] ?>"><?= e(ucfirst($acc['account_type'])) ?> (<?= e($acc['account_number']) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Target Amount (BDT)</label>
                        <input type="number" class="form-control" name="target_amount" id="editGoalTargetAmount" min="1" max="100000000" step="0.01" required>
                    </div>
                    <div class="mb-0">
                        <label class="form-label small fw-semibold">Target Date</label>
                        <input type="date" class="form-control" name="target_date" id="editGoalTargetDate">
                    </div>
                </div>
                <div class="modal-footer border-top">
                    <button type="button" class="btn btn-light border rounded-pill px-3" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary rounded-pill px-4 fw-semibold">Save Changes</button>
                </div>
            </form>
        </div>
    </div>
    </div>

    <script>
    document.addEventListener('DOMContentLoaded', () => {
        const modalEl = document.getElementById('editGoalModal');
        if (!modalEl || !window.bootstrap) return;
        const modal = new bootstrap.Modal(modalEl);

        document.querySelectorAll('.btn-edit-goal').forEach((btn) => {
            btn.addEventListener('click', () => {
                document.getElementById('editGoalId').value = btn.getAttribute('data-goal-id') || '';
                document.getElementById('editGoalName').value = btn.getAttribute('data-goal-name') || '';
                document.getElementById('editGoalAccountId').value = btn.getAttribute('data-account-id') || '';
                document.getElementById('editGoalTargetAmount').value = btn.getAttribute('data-target-amount') || '';
                document.getElementById('editGoalTargetDate').value = btn.getAttribute('data-target-date') || '';
                modal.show();
            });
        });
    });
    </script>
    <?php
}
