<?php
require_once 'auth.php';
require_admin_login();
require_once 'db.php';
require_once 'activity_logger.php';

$successMessage = '';
$errorMessage = '';

// Handle POST actions: create_backup, restore_backup, delete_backup
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $backupDir = __DIR__ . '/backups';
    if (!is_dir($backupDir)) mkdir($backupDir, 0755, true);

    if ($_POST['action'] === 'create_backup') {
        try {
            $dbName = $pdo->query('SELECT DATABASE()')->fetchColumn();
            $timestamp = date('Y-m-d_His');
            $backupFile = $backupDir . '/backup_' . $timestamp . '.sql';

            // Try mysqldump (best fidelity)
            if (isset($DB_HOST, $DB_USER, $DB_PASS, $DB_NAME)) {
                $mysqldumpCmd = "mysqldump --host={$DB_HOST} --user={$DB_USER} --password={$DB_PASS} --routines --triggers --events --single-transaction --quick {$DB_NAME} > \"{$backupFile}\"";
                exec($mysqldumpCmd, $cmdOut, $cmdStatus);
                if ($cmdStatus === 0 && file_exists($backupFile) && filesize($backupFile) > 0) {
                    logActivity('backup_create', "Database backup created (mysqldump): " . basename($backupFile));
                    $successMessage = 'Backup created successfully: ' . basename($backupFile) . ' (created with mysqldump)';
                } else {
                    // Fallback: PHP dumper
                    $output = "-- DARLa HRIS Database Backup\n";
                    $output .= "-- Generated on: " . date('Y-m-d H:i:s') . "\n";
                    $output .= "-- Database: {$dbName}\n\n";
                    $output .= "SET FOREIGN_KEY_CHECKS=0;\n";
                    $output .= "SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n";
                    $output .= "SET AUTOCOMMIT=0;\n";
                    $output .= "START TRANSACTION;\n\n";
                    $stmt = $pdo->query("SHOW TABLES");
                    $tables = $stmt->fetchAll(PDO::FETCH_COLUMN);
                    foreach ($tables as $table) {
                        $stmt = $pdo->query("SHOW CREATE TABLE `{$table}`");
                        $createTable = $stmt->fetch();
                        $output .= "-- Table structure for `{$table}`\n";
                        $output .= "DROP TABLE IF EXISTS `{$table}`;\n";
                        $output .= $createTable['Create Table'] . ";\n\n";
                        $stmt = $pdo->query("SELECT * FROM `{$table}`");
                        $rows = $stmt->fetchAll();
                        if (!empty($rows)) {
                            $output .= "-- Dumping data for table `{$table}` (" . count($rows) . " rows)\n";
                            $output .= "INSERT INTO `{$table}` VALUES\n";
                            $values = [];
                            foreach ($rows as $row) {
                                $rowValues = [];
                                foreach ($row as $value) {
                                    if ($value === null) $rowValues[] = 'NULL';
                                    else $rowValues[] = $pdo->quote($value);
                                }
                                $values[] = '(' . implode(',', $rowValues) . ')';
                            }
                            $output .= implode(",\n", $values) . ";\n\n";
                        } else {
                            $output .= "-- No data for table `{$table}`\n\n";
                        }
                    }
                    $output .= "COMMIT;\n";
                    $output .= "SET FOREIGN_KEY_CHECKS=1;\n";
                    file_put_contents($backupFile, $output);
                    logActivity('backup_create', "Database backup created: " . basename($backupFile));
                    $successMessage = 'Backup created successfully: ' . basename($backupFile) . ' (created with PHP dumper)';
                }
            } else {
                throw new Exception('Database credentials not available for mysqldump or PHP dump.');
            }
        } catch (Exception $e) {
            $errorMessage = 'Error creating backup: ' . htmlspecialchars($e->getMessage());
        }

    } elseif ($_POST['action'] === 'restore_backup') {
        try {
            if (!isset($_FILES['backup_file']) || $_FILES['backup_file']['error'] !== UPLOAD_ERR_OK) {
                throw new Exception('No file uploaded or upload error occurred.');
            }
            $uploadedFile = $_FILES['backup_file']['tmp_name'];

            // Prefer mysql CLI for restore
            if (isset($DB_HOST, $DB_USER, $DB_PASS, $DB_NAME)) {
                $mysqlCmd = "mysql --host={$DB_HOST} --user={$DB_USER} --password={$DB_PASS} {$DB_NAME} < \"{$uploadedFile}\"";
                exec($mysqlCmd, $out, $ret);
                if ($ret === 0) {
                    $filename = $_FILES['backup_file']['name'] ?? 'uploaded.sql';
                    logActivity('backup_restore', "Database restored from backup file (mysql CLI): {$filename}");
                    $successMessage = 'Database restored successfully from backup file.';
                } else {
                    // Fallback: use mysqli multi_query
                    $sql = file_get_contents($uploadedFile);
                    if ($sql === false) throw new Exception('Could not read backup file for fallback restore.');
                    $mysqli = new mysqli($DB_HOST, $DB_USER, $DB_PASS, $DB_NAME);
                    if ($mysqli->connect_errno) throw new Exception('MySQLi connection failed: ' . $mysqli->connect_error);
                    $mysqli->query('SET FOREIGN_KEY_CHECKS=0');
                    if ($mysqli->multi_query($sql)) {
                        do {
                            if ($result = $mysqli->store_result()) { $result->free(); }
                        } while ($mysqli->more_results() && $mysqli->next_result());
                        $mysqli->query('SET FOREIGN_KEY_CHECKS=1');
                        $filename = $_FILES['backup_file']['name'] ?? 'uploaded.sql';
                        logActivity('backup_restore', "Database restored from backup file (PHP fallback): {$filename}");
                        $successMessage = 'Database restored successfully from backup file (fallback).';
                    } else {
                        $err = $mysqli->error;
                        $mysqli->query('SET FOREIGN_KEY_CHECKS=1');
                        throw new Exception('Fallback restore failed: ' . $err);
                    }
                }
            } else {
                throw new Exception('Database credentials missing for restore.');
            }
        } catch (Exception $e) {
            $errorMessage = 'Error restoring backup: ' . htmlspecialchars($e->getMessage());
            try { $pdo->exec('SET FOREIGN_KEY_CHECKS=1'); } catch (Exception $e2) { }
        }

    } elseif ($_POST['action'] === 'delete_backup') {
        $backupFile = $_POST['backup_file'] ?? '';
        if (!empty($backupFile)) {
            $backupPath = $backupDir . '/' . basename($backupFile);
            if (file_exists($backupPath) && unlink($backupPath)) {
                logActivity('backup_delete', "Backup file deleted: {$backupFile}");
                $successMessage = 'Backup file deleted successfully.';
            } else {
                $errorMessage = 'Error deleting backup file.';
            }
        }
    }
}

// Get list of existing backups
$backupDir = __DIR__ . '/backups';
$backups = [];
if (is_dir($backupDir)) {
    $files = glob($backupDir . '/backup_*.sql');
    rsort($files);
    foreach ($files as $file) {
        $backups[] = [
            'filename' => basename($file),
            'size' => filesize($file),
            'date' => date('Y-m-d H:i:s', filemtime($file)),
        ];
    }
}

require_once 'header.php';
?>

<!-- Breadcrumb -->
<ol class="breadcrumb mb-3">
    <li class="breadcrumb-item"><a href="index.php">Dashboard</a></li>
    <li class="breadcrumb-item active">Backup &amp; Restore</li>
</ol>

<!-- Alerts -->
<?php if (!empty($errorMessage)): ?>
    <div class="alert alert-danger alert-dismissible fade show" role="alert">
        <?= htmlspecialchars($errorMessage) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endif; ?>
<?php if (!empty($successMessage)): ?>
    <div class="alert alert-success alert-dismissible fade show" role="alert">
        <?= htmlspecialchars($successMessage) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endif; ?>

<!-- Backup / Restore Cards -->
<div class="row g-3 mb-4">
    <div class="col-md-6">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white border-bottom">
                <h5 class="card-title mb-0"><i class="fas fa-download me-2 text-primary"></i> Create Backup</h5>
            </div>
            <div class="card-body">
                <p class="text-muted mb-3">Create a complete backup of your employee database.</p>
                <form method="post">
                    <input type="hidden" name="action" value="create_backup">
                    <button type="submit" class="btn btn-primary w-100"><i class="fas fa-database me-1"></i> Create Backup Now</button>
                </form>
                <div class="mt-3 p-2 bg-light rounded">
                    <small class="text-muted"><strong>What's included:</strong> All tables and data.</small>
                </div>
            </div>
        </div>
    </div>

    <div class="col-md-6">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white border-bottom">
                <h5 class="card-title mb-0"><i class="fas fa-upload me-2 text-primary"></i> Restore Backup</h5>
            </div>
            <div class="card-body">
                <p class="text-muted mb-3">Restore your database from a backup file. <strong class="text-danger">Warning: This will replace all current data!</strong></p>
                <form method="post" enctype="multipart/form-data">
                    <input type="hidden" name="action" value="restore_backup">
                    <div class="mb-3">
                        <label for="backup_file" class="form-label">Select Backup File</label>
                        <input type="file" class="form-control" id="backup_file" name="backup_file" accept=".sql" required>
                        <small class="text-muted">Only .sql files are accepted</small>
                    </div>
                    <button type="submit" class="btn btn-warning w-100" onclick="return confirm('Are you sure you want to restore this backup? This will replace all current data!');"><i class="fas fa-upload me-1"></i> Restore Backup</button>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- Existing Backups -->
<div class="card border-0 shadow-sm">
    <div class="card-header bg-white border-bottom d-flex justify-content-between align-items-center">
        <h5 class="card-title mb-0"><i class="fas fa-folder me-2 text-primary"></i> Existing Backups</h5>
        <span class="badge bg-primary"><?= count($backups) ?> backup<?= count($backups) === 1 ? '' : 's' ?></span>
    </div>
    <div class="card-body p-0">
        <?php if (empty($backups)): ?>
            <div class="text-center py-5">
                <i class="fas fa-inbox fa-3x text-muted mb-3 d-block"></i>
                <p class="text-muted mb-0">No backups found. Create your first backup above.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="employee-table">
                    <thead>
                    <tr>
                        <th>Filename</th>
                        <th class="text-center">Date Created</th>
                        <th class="text-center">Size</th>
                        <th class="text-center">Actions</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($backups as $backup): ?>
                        <tr>
                            <td>
                                <i class="fas fa-file-code me-2 text-primary"></i>
                                <strong><?= htmlspecialchars($backup['filename']) ?></strong>
                            </td>
                            <td class="text-center">
                                <small class="text-muted"><?= htmlspecialchars($backup['date']) ?></small>
                            </td>
                            <td class="text-center">
                                <span class="badge bg-secondary"><?= number_format($backup['size'] / 1024, 2) ?> KB</span>
                            </td>
                            <td class="text-center">
                                <div class="btn-group btn-group-sm" role="group">
                                    <a href="download_backup.php?file=<?= urlencode($backup['filename']) ?>" class="btn btn-outline-primary" title="Download"><i class="fas fa-download"></i></a>
                                    <form method="post" class="d-inline" onsubmit="return confirm('Are you sure you want to delete this backup?');">
                                        <input type="hidden" name="action" value="delete_backup">
                                        <input type="hidden" name="backup_file" value="<?= htmlspecialchars($backup['filename']) ?>">
                                        <button type="submit" class="btn btn-outline-danger" title="Delete"><i class="fas fa-trash"></i></button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once 'footer.php'; ?>
