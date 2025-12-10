<?php

function updateEmployee($location, $code, $name, $role, $verificationType) {
    $url = "http://192.168.1.240:82/iclock/webservice.asmx/UpdateEmployee";

    $postFields = http_build_query([
        "UserName" => "essl",
        "Password" => "essl",
        "EmployeeLocation" => $location,
        "EmployeeCode" => $code,
        "EmployeeName" => $name,
        "EmployeeRole" => $role,
        "EmployeeVerificationType" => $verificationType
    ]);

    $headers = [
        "Content-Type: application/x-www-form-urlencoded",
        "SOAPAction: \"http://tempuri.org/UpdateEmployeeEx\""
    ];

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $postFields);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

    $response = curl_exec($ch);

    if (curl_errno($ch)) {
        echo "Error updating the user $code: " . curl_error($ch) . "\n";
        curl_close($ch);
        return null;
    }

    curl_close($ch);

    // Handle the XML response
    $xml = simplexml_load_string($response);
    if (!$xml) {
        echo "Failed to parse XML for Employee $code\n";
        return null;
    }

    $namespaces = $xml->getNamespaces(true);
    if (isset($namespaces[""])) {
        $xml->registerXPathNamespace("ns", $namespaces[""]);
        $results = $xml->xpath("//ns:string");
        if ($results && isset($results[0])) {
            return (string) $results[0];
        }
    }

    return "No result returned in XML";
}

$csvFile = "C:\laragon\www\employees.csv";

if (!file_exists($csvFile)) {
    die("CSV file not found: $csvFile\n");
}

$handle = fopen($csvFile, "r");

if ($handle === false) {
    die("Failed to open the CSV file.\n");
}

// Skip header
fgetcsv($handle);

while (($row = fgetcsv($handle)) !== false) {
    // Remove quotes and trim extra whitespace
    $row = array_map(function($value) {
        return trim($value, " \t\n\r\0\x0B'\"");
    }, $row);

    if (count($row) < 5) {
        echo "Skipping invalid row: " . implode(",", $row) . "\n";
        continue;
    }

    list($location, $code, $name, $role, $verificationType) = $row;

    $result = updateEmployee($location, $code, $name, $role, $verificationType);
    echo "Updated $code: $result\n";
}

fclose($handle);
