<?php
declare(strict_types=1);

// =========================
// CONFIGURATION
// =========================
$biometricBaseUrl = "http://192.168.1.240:82/iclock/webservice.asmx";
$hrmsBaseUrl = "https://handysolver.myhandydash.com/backend/web/mii/api/v1/mii-table-fields";
$biometricAuth = ["UserName" => "essl", "Password" => "essl"];
$locationName = "Haryana";
$retentionDays = 1;

$logFile = __DIR__ . "/biometric_error.log";
$dbFile = __DIR__ . "/staged_users.sqlite";

$LOG_LEVEL = 'INFO';

$lastHashes = [];
$hrmsUsersId = [];
$lastYiiApiCall = 0;
$userIsEmptyInBiometric = 0;
$yesterdayDataProcessed = false;

set_time_limit(0);
ignore_user_abort(true);
initDeletedUsersDB($dbFile);

// =========================
// SQLITE INITIALIZATION
// =========================
function initDeletedUsersDB($dbFile) {
    $db = new SQLite3($dbFile);
    $db->exec("
        CREATE TABLE IF NOT EXISTS deleted_users (
            employee_code TEXT PRIMARY KEY,
            deleted_at TEXT
        )
    ");
    $db->close();
}

// =========================
// LOGGING
// =========================
function logMessage($message, $level = 'INFO') {
    global $LOG_LEVEL;

    $levels = ['DEBUG'=>1, 'INFO'=>2, 'WARN'=>3, 'ERROR'=>4];
    if ($levels[$level] < $levels[$LOG_LEVEL]) return;

    $time = date('H:i:s');

    $bt = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2);
    $caller = isset($bt[1]) ? basename($bt[1]['file']) . ':' . $bt[1]['line'] : '';

    $colors = [
        'INFO'  => "\033[32m",
        'WARN'  => "\033[33m",
        'ERROR' => "\033[31m",
        'DEBUG' => "\033[36m"
    ];
    $reset = "\033[0m";

    $symbol = [
        'INFO'  => '[+]',
        'WARN'  => '[!]',
        'ERROR' => '[-]',
        'DEBUG' => '[~]'
    ][$level] ?? '[?]';

    // Build caller text only if exists
    $callerText = $caller ? " [$caller]" : '';

    echo "{$colors[$level]}$symbol [$level] [$time]$callerText $message{$reset}\n";
}

function logError($message) {
    global $logFile;
    file_put_contents($logFile, "[" . date("Y-m-d H:i:s") . "] $message\n", FILE_APPEND);
}


// =========================
// SQLITE QUEUE MANAGEMENT
// =========================
function queueUserForDeletion($employeeCode) {
    global $dbFile;

    $db = new SQLite3($dbFile);
    $check = $db->prepare("SELECT COUNT(*) cnt FROM deleted_users WHERE employee_code = :c");
    $check->bindValue(':c', $employeeCode);
    $res = $check->execute()->fetchArray(SQLITE3_ASSOC);
    if ($res['cnt'] == 0) {
        $stmt = $db->prepare("INSERT INTO deleted_users (employee_code, deleted_at) VALUES (:c, :t)");
        $stmt->bindValue(':c', $employeeCode);
        $stmt->bindValue(':t', date('Y-m-d H:i:s'));
        $stmt->execute();
        logMessage("Queued $employeeCode for deletion", 'DEBUG');
    }
    $db->close();
}

function getUsersDueForDeletion($retentionDays) {
    global $dbFile;

    $thresholdTimestamp = time() - ($retentionDays * 86400);
    $threshold = date('Y-m-d H:i:s', $thresholdTimestamp);

    $db = new SQLite3($dbFile);
    $stmt = $db->prepare("SELECT employee_code FROM deleted_users WHERE deleted_at <= :t");
    $stmt->bindValue(':t', $threshold);
    $rs = $stmt->execute();

    $u = [];
    while ($row = $rs->fetchArray(SQLITE3_ASSOC)) {
        $u[] = $row['employee_code'];
    }
    $db->close();
    return $u;
}

function removeUserFromQueue($employeeCode) {
    global $dbFile;
    $db = new SQLite3($dbFile);
    $stmt = $db->prepare("DELETE FROM deleted_users WHERE employee_code = :c");
    $stmt->bindValue(':c', $employeeCode);
    $stmt->execute();
    $db->close();
    logMessage("Removed $employeeCode from queue", 'DEBUG');
}

// =========================
// SOAP / API WRAPPERS
// =========================
function sendSoapRequest($url, $postFields, $isJson = false, $soapAction = null) {
    $headers = $isJson
        ? ["Content-Type: application/json"]
        : ["Content-Type: application/x-www-form-urlencoded"];

    if ($soapAction) {
        $headers[] = "SOAPAction: \"$soapAction\"";
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS => $isJson ? json_encode($postFields) : http_build_query($postFields),
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
    ]);

    $response = curl_exec($ch);

    if (curl_errno($ch)) {
        logMessage("CURL Error: " . curl_error($ch), 'ERROR');
        logError("CURL Error: " . curl_error($ch) . " (URL: $url)");
        curl_close($ch);
        return null;
    }

    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode >= 400) {
        logMessage("HTTP Error $httpCode from $url", 'ERROR');
        logError("HTTP Error $httpCode from $url");
        return null;
    }

    return $response;
}

function parseXmlStringResponse($response) {
    libxml_use_internal_errors(true);
    $xml = simplexml_load_string($response);
    if (!$xml) return null;

    $node = $xml->xpath("//*[local-name()='string']");
    if (!empty($node)) return trim((string)$node[0]);

    return trim((string)$xml);
}

function fetchSoapResponse($method, $params = [], $json = false, $soapAction = null) {
    global $biometricBaseUrl, $biometricAuth;

    $url = "$biometricBaseUrl/$method";

    $res = sendSoapRequest($url, array_merge($biometricAuth, $params), $json, $soapAction);
    if (!$res) return null;

    $parsed = parseXmlStringResponse($res);
    if (!$parsed || stripos($parsed, 'error') !== false) return null;

    return $parsed;
}

// =========================
// DEVICE API FUNCTIONS
// =========================
function fetchUserLogs($location) {
    return fetchSoapResponse("GetEmployeeCodes", ["EmployeeLocation" => $location]);
}

function fetchPunchLogs($code, $date) {
    return fetchSoapResponse("GetEmployeePunchLogs", [
        "EmployeeCode" => $code,
        "AttendanceDate" => $date
    ]);
}

function deleteUsersInBiometric($code) {
    // return fetchSoapResponse("DeleteEmployee", ["EmployeeCode" => $code]);
}

function updateEmployee(
    $location,
    $code,
    $name,
    $role,
    $verificationType
) {
    return fetchSoapResponse(
        "UpdateEmployee",
        [
            "EmployeeLocation" => $location,
            "EmployeeCode" => $code,
            "EmployeeName" => $name,
            "EmployeeRole" => $role,
            "EmployeeVerificationType" => $verificationType
        ],
        false,
        "http://tempuri.org/UpdateEmployeeEx"
    );
}

// =========================
// HRMS API FUNCTIONS
// =========================
function fetchHRMSUsersData() {
    global $hrmsBaseUrl;
    $url = "$hrmsBaseUrl/biometric-user-save";
    $res = sendSoapRequest($url, [], true);
    return $res ? json_decode($res) : null;
}

function sendToHRMS($payloadData) {
    global $hrmsBaseUrl;
    $url = "$hrmsBaseUrl/biometric-save-data";

    $response = sendSoapRequest($url, $payloadData, true);
    if (!$response) {
        logMessage("Failed to send punch data to HRMS", 'ERROR');
        logError("Failed to send punch data to HRMS");
    } else {
        logMessage("Punch data successfully sent to HRMS", 'DEBUG');
    }
}

function fetchAndUpdateEmployeeDetails() {
    global $locationName;
    $ids = [];
    $data = fetchHRMSUsersData();

    if (empty($data) || $data->status !== 'success' || empty($data->payload)) {
        logMessage("HRMS user list empty", 'WARN');
        return [];
    }

    foreach ($data->payload as $user) {
        if (isset($user->employee_code, $user->Employee_name)) {
            updateEmployee($locationName, $user->employee_code, $user->Employee_name, "normal", "1");
            $ids[] = $user->employee_code;
        } else {
            logMessage("Skipped user with missing employee_code or name.", 'WARN');
        }
    }
    return $ids;
}

// =========================
// MAIN LOOP
// =========================
logMessage("Starting biometric sync", 'INFO');

while (true) {
    try {
        $changed = false;
        $newHashes = [];
        $allPunchData = [];
        $now = time();
        $date = date("Y-m-d");
        $currentHour = (int)date('H');

        // Every 2 minutes call Yii2 API
        if ($now - $lastYiiApiCall >= 120) {
            $url = "$hrmsBaseUrl/attendance-script-email";

            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_SSL_VERIFYHOST => false,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_TIMEOUT => 10
            ]);
            $resp = curl_exec($ch);

            if (curl_errno($ch)) {
                logMessage("Yii2 API CURL Error: " . curl_error($ch), 'ERROR');
                logError("CURL Error: " . curl_error($ch) . " (URL: $url)");
            }
            curl_close($ch);
            $lastYiiApiCall = $now;
        }

        // Fetch biometric users
        $employeeCodesRaw = fetchUserLogs($locationName);
        if (empty($employeeCodesRaw)) {
            $userIsEmptyInBiometric++;
            logMessage("Biometric returned zero users ($userIsEmptyInBiometric times)", 'WARN');

            if ($userIsEmptyInBiometric >= 2) {
                fetchAndUpdateEmployeeDetails();
                $userIsEmptyInBiometric = 0;
            }

            sleep(10);
            continue;
        }

        $userIsEmptyInBiometric = 0;
        $employeeCodes = explode(",", $employeeCodesRaw);

        // Process today's data
        foreach ($employeeCodes as $employeeCode) {
            $punchString = fetchPunchLogs($employeeCode, $date);

            if (!$punchString) {
                logMessage("No punch data for employee $employeeCode on $date.", 'DEBUG');
                continue;
            }

            $hash = md5($employeeCode . $date . $punchString);
            $newHashes[$employeeCode . '_' . $date] = $hash;

            if (!isset($lastHashes[$employeeCode . '_' . $date]) || $lastHashes[$employeeCode . '_' . $date] !== $hash) {
                $changed = true;
            }

            $punches = array_values(array_filter(array_map("trim", explode(";", $punchString)), fn($val) => strtotime($val) !== false));

            if (empty($punches)) continue;

            $allPunchData[] = [
                "employee_id" => $employeeCode,
                "status" => "Present",
                "date" => $date,
                "start_date" => $punches[0] ?? '',
                "end_date" => $punches[1] ?? '',
            ];
        }

        // If before 10 AM, also process yesterday's data (only once)
        if ($currentHour < 10 && !$yesterdayDataProcessed) {
            $yesterday = date("Y-m-d", strtotime("-1 day"));
            logMessage("Time is before 10 AM, processing yesterday's data once ($yesterday)", 'INFO');

            foreach ($employeeCodes as $employeeCode) {
                $punchString = fetchPunchLogs($employeeCode, $yesterday);

                if (!$punchString) {
                    logMessage("No punch data for employee $employeeCode on $yesterday.", 'DEBUG');
                    continue;
                }

                $hash = md5($employeeCode . $yesterday . $punchString);
                $newHashes[$employeeCode . '_' . $yesterday] = $hash;

                if (!isset($lastHashes[$employeeCode . '_' . $yesterday]) || $lastHashes[$employeeCode . '_' . $yesterday] !== $hash) {
                    $changed = true;
                }

                $punches = array_values(array_filter(array_map("trim", explode(";", $punchString)), fn($val) => strtotime($val) !== false));

                if (empty($punches)) continue;

                $allPunchData[] = [
                    "employee_id" => $employeeCode,
                    "status" => "Present",
                    "date" => $yesterday,
                    "start_date" => $punches[0] ?? '',
                    "end_date" => $punches[1] ?? '',
                ];
            }
            
            $yesterdayDataProcessed = true;
            logMessage("Yesterday's data processed successfully. Will not process again today.", 'INFO');
        }
        
        // Reset flag after 10 AM for next day
        if ($currentHour >= 10 && $yesterdayDataProcessed) {
            $yesterdayDataProcessed = false;
        }

        if ($changed) {
            $lastHashes = $newHashes;

            $hrmsUsersId = fetchAndUpdateEmployeeDetails();

            if (!empty($allPunchData)) {
                $recordCount = count($allPunchData);
                logMessage("Sending $recordCount punch records to System", 'INFO');
                sendToHRMS($allPunchData);
            } else {
                logMessage("No valid punch data to send", 'WARN');
                sleep(20);
                continue;
            }

            // Handle deletion queue
            $missing = array_diff($employeeCodes, $hrmsUsersId);
            foreach ($missing as $code) queueUserForDeletion($code);
    
            $due = getUsersDueForDeletion($retentionDays);
            foreach ($due as $code) {
                deleteUsersInBiometric($code);
                removeUserFromQueue($code);
            }
            logMessage("Waiting for new entries...", 'INFO');
            sleep(10);
        }
    } catch (Exception $e) {
        logMessage("Exception: " . $e->getMessage(), 'ERROR');
        logError($e->getMessage());
    }

    sleep(10);
}
