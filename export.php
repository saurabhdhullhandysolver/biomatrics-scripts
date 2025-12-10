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
function fetchSoapResponse($method, $params = [], $isJson = false, $soapAction = null) {
    $url = "http://192.168.1.240:82/iclock/webservice.asmx/$method";
    $defaultParams = [
        "UserName" => "essl",
        "Password" => "essl",
    ];
    $response = sendSoapRequest($url, array_merge($defaultParams, $params), $isJson, $soapAction);
    return $response ? parseXmlStringResponse($response) : null;
}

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



// --- Main Processing ---
echo "---- Starting Biometric Data Export ----\r\n";

$employeeCodesRaw = fetchUserLogs("Haryana");

if (empty($employeeCodesRaw)) {
    echo "No biometric users found.\r\n";
    exit;
}

$employeeCodes = explode(",", $employeeCodesRaw);

$startDate = new DateTime("2025-07-01");
$endDate = new DateTime();
$endDate->setTime(0, 0, 0);

$csvFile = fopen("biometric_punch_logs.csv", "w");
fputcsv($csvFile, ["Employee ID", "Date", "Punch In", "Punch Out", "Status"]);

foreach ($employeeCodes as $employeeCode) {
    $currentDate = clone $startDate;
    while ($currentDate <= $endDate) {
        $dateStr = $currentDate->format("Y-m-d");
        $punchString = fetchPunchLogs($employeeCode, $dateStr);

        if ($punchString) {

            $punches = array_values(array_filter(array_map("trim", explode(";", $punchString)), function ($val) {
                return strtotime($val) !== false;
            }));

            $punchIn = $punches[0] ?? '';
            $punchOut = $punches[1] ?? '';
            $status = (!empty($punchIn) || !empty($punchOut)) ? 'Present' : 'Absent';

            fputcsv($csvFile, [$employeeCode, $dateStr, $punchIn, $punchOut, $status]);
            echo "Fetched logs for $employeeCode on $dateStr: In: $punchIn Out: $punchOut\r\n";
        } else {
            // Even if no data, write Absent record
            fputcsv($csvFile, [$employeeCode, $dateStr, '', '', 'Absent']);
            echo "No data for $employeeCode on $dateStr\r\n";
        }

        $currentDate->modify('+1 day');
    }
}

fclose($csvFile);

echo "---- Data export completed. File: biometric_punch_logs.csv ----\r\n";
