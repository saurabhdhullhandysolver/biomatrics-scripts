<?php

/**
 * Sends an HTTP SOAP or JSON request using cURL.
 */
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
        echo "CURL Error: " . curl_error($ch) . "\r\n";
        curl_close($ch);
        return null;
    }

    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode >= 400) {
        error_log("HTTP Error $httpCode from $url");
        return null;
    }

    return $response;
}

/**
 * Parses XML string and returns the first `string` element value.
 */
function parseXmlStringResponse($response) {
    libxml_use_internal_errors(true);
    $xml = simplexml_load_string($response);
    if (!$xml) {
        error_log("Failed to parse XML: " . print_r(libxml_get_errors(), true));
        return null;
    }

    $namespaces = $xml->getNamespaces(true);
    $prefix = isset($namespaces[""]) ? "ns" : null;
    if ($prefix) {
        $xml->registerXPathNamespace($prefix, $namespaces[""]);
        $results = $xml->xpath("//$prefix:string");
        return isset($results[0]) ? (string) $results[0] : null;
    }

    return null;
}

// --- SOAP Wrappers for Biometric System ---

function fetchUserDetails($employeeCode) {
    return fetchSoapResponse("GetEmployeeDetails", [
        "EmployeeCode" => $employeeCode
    ]);
}

function fetchUserLogs($location) {
    return fetchSoapResponse("GetEmployeeCodes", [
        "EmployeeLocation" => $location
    ]);
}

function fetchPunchLogs($employeeCode, $date) {
    return fetchSoapResponse("GetEmployeePunchLogs", [
        "EmployeeCode" => $employeeCode,
        "AttendanceDate" => $date
    ]);
}

function deleteUsersInBiometric($employeeCode) {
    return fetchSoapResponse("DeleteEmployee", [
        "EmployeeCode" => $employeeCode
    ]);
}

function updateEmployee($location, $code, $name, $role, $verificationType) {
    return fetchSoapResponse("UpdateEmployee", [
        "EmployeeLocation" => $location,
        "EmployeeCode" => $code,
        "EmployeeName" => $name,
        "EmployeeRole" => $role,
        "EmployeeVerificationType" => $verificationType
    ], false, "http://tempuri.org/UpdateEmployeeEx");
}

/**
 * Common SOAP fetcher
 */
function fetchSoapResponse($method, $params = [], $isJson = false, $soapAction = null) {
    $url = "http://192.168.1.221:85/iclock/webservice.asmx/$method";
    $defaultParams = [
        "UserName" => "essl",
        "Password" => "essl",
    ];
    $response = sendSoapRequest($url, array_merge($defaultParams, $params), $isJson, $soapAction);
    return $response ? parseXmlStringResponse($response) : null;
}

// --- HRMS API ---
function sendToHRMS($payloadData) {
    $url = "https://hops.humfauji.in/backend/web/mii/api/v1/mii-table-fields/biometric-save-data";
    $response = sendSoapRequest($url, $payloadData, true);
    echo $response ? "Data sent successfully.\r\n" : "Failed to send data.\r\n";
}

function fetchHRMSUsersData() {
    $url = "https://hops.humfauji.in/backend/web/mii/api/v1/mii-table-fields/biometric-user-save";
    $response = sendSoapRequest($url, [], true);
    return $response ? json_decode($response) : null;
}

// --- Main Processing Loop ---
while (true) {
    echo "---- Starting Biometric Sync Cycle ----\r\n";
    $allPunchData = [];
    $hrmsUsersId = [];
    $biometricUsersId = [];

    $userData = fetchHRMSUsersData();
    if (!$userData || $userData->status !== 'success' || empty($userData->payload)) {
        echo "No valid user data received.\r\n";
    } else {
        echo "All user fetched.\r\n";
        foreach ($userData->payload as $user) {
            if (isset($user->employee_code, $user->Employee_name)) {
                updateEmployee("DELHI", $user->employee_code, $user->Employee_name, "normal", "1");
                $hrmsUsersId[] = $user->employee_code;
            }
        }
    }

    $employeeCodesRaw = fetchUserLogs("DELHI");
    if (empty($employeeCodesRaw)) {
        echo "No biometric users found. Exiting loop.\r\n";
        sleep(10);
        continue;
    }

    $employeeCodes = explode(",", $employeeCodesRaw);
    $date = date("Y-m-d");

    foreach ($employeeCodes as $employeeCode) {
        $biometricUsersId[] = $employeeCode;
        $punchString = fetchPunchLogs($employeeCode, $date);

        if (!$punchString) {
            echo "No punch data for employee $employeeCode.\r\n";
            continue;
        }

        $punches = array_values(array_filter(array_map("trim", explode(";", $punchString)), function ($val) {
            return strtotime($val) !== false;
        }));

        if (empty($punches)) {
            continue;
        }

        $allPunchData[] = [
            "employee_id" => $employeeCode,
            "status" => "Present",
            "date" => $date,
            "start_date" => $punches[0] ?? '',
            "end_date" => $punches[1] ?? '',
        ];
    }

    if (!empty($allPunchData)) {
        sendToHRMS($allPunchData);
    } else {
        echo "No valid punch data to send.\r\n";
    }

    // Delete employees no longer in HRMS
    // $deletedEmployeeCodes = array_diff($biometricUsersId, $hrmsUsersId);
    // foreach ($deletedEmployeeCodes as $employeeCode) {
    //     echo "Deleting user $employeeCode from biometric system.\r\n";
    //     deleteUsersInBiometric($employeeCode);
    // }

    echo "Sleeping for 60 seconds...\r\n";
    sleep(60);
}
