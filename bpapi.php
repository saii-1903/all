<?php
session_start();
include("dbcon.php"); // mysqli $link
include("initlog.php"); // $logger
header("Content-Type: application/json");

    // Only accept raw JSON POST
    $rawInput = file_get_contents('php://input');
    if (is_object($logger)) {
        $logger->info("Received JSON: " . $rawInput);
    } else {
        error_log("Received JSON: " . $rawInput);
    }
    file_put_contents(__DIR__ . '/input_payload.json', $rawInput);

    // Send to ML server
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => 'http://ls.towerstay.com/ls/api/wearable',
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => $rawInput
    ]);
    $server_response = curl_exec($ch);
    $curl_error = curl_error($ch);
    $http_code  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if (!$server_response || $http_code != 200) {
        http_response_code($http_code);
        echo json_encode(["error" => "ML server failed: ".($curl_error ?: "HTTP $http_code")]);
        exit;
    }

    if (is_object($logger)) $logger->debug("ML server raw response: ".substr($server_response,0,500));

    // Decode JSON
    $remote_json = json_decode($server_response, true);
    if (!is_array($remote_json)) {
        http_response_code(500);
        echo json_encode(["error" => "Invalid JSON from ML server"]);
        exit;
    }

    if (isset($remote_json['data']) && is_array($remote_json['data'])) {
        $data = $remote_json['data'];
    } else {
        $data = $remote_json;
    }

    if (is_object($logger)) {
        $logger->info("Prediction result from ML server: " . json_encode($data));
        $logger->debug("Decoded JSON data", $data);
    } else {
        error_log("Prediction result from ML server: " . json_encode($data));
    }

    // Map fields
    $payload = [];
    $payload['DeviceMACAddress'] = $data['DeviceID'] ?? $data['DeviceMACAddress'] ?? "";
    $payload['DeviceMACAddress'] = strtoupper(trim($payload['DeviceMACAddress']));
    $payload['SN']  = $data['SN']  ?? $data['seqNum']  ?? 0;
    $payload['SNP'] = $data['SNP'] ?? $data['seqPart'] ?? 0;
    $payload['LS_computed_sys'] = $data['LS_computed_sys'] ?? $data['Pred_SBP'] ?? $data['Actual_SBP'] ?? null;
    $payload['LS_computed_dia'] = $data['LS_computed_dia'] ?? $data['Pred_DBP'] ?? $data['Actual_DBP'] ?? null;
    $payload['glucose'] = $data['glucose'] ?? $data['Pred_Glucose'] ?? null;
    $payload['Hb'] = $data['Hb'] ?? $data['Pred_Hb'] ?? null;
    $payload['BPSystolic']  = $data['Actual_SBP'] ?? $data['Pred_SBP'] ?? null;
    $payload['BPDiastolic'] = $data['Actual_DBP'] ?? $data['Pred_DBP'] ?? null;
    $payload['temperature'] = $data['temperature'] ?? null;
    $payload['pleth']       = isset($data['Pleth']) ? json_encode($data['Pleth']) : null;
    $payload['irWave']      = isset($data['PlethWave']) ? json_encode($data['PlethWave']) : null;
    $payload['allIr']       = isset($data['allIr']) ? json_encode($data['allIr']) : null;
    $payload['allStatus']   = isset($data['allStatus']) ? json_encode($data['allStatus']) : null;
    $payload['allPi']       = isset($data['allPi']) ? json_encode($data['allPi']) : null;
    $payload['allPr']       = isset($data['allPr']) ? json_encode($data['allPr']) : null;
    $payload['allSpo2']     = isset($data['allSpo2']) ? json_encode($data['allSpo2']) : null;

    // Save into DB
    saveData(
        $payload,
        $payload['DeviceMACAddress'],
        $payload['SN'],
        $payload['SNP']
    );

    // Return ML server response to client
    http_response_code($http_code);
    header('Content-Type: application/json');
    echo $server_response;
    exit;

// ===== FUNCTIONS =====
function saveData($payload, $deviceId, $seq_num, $seq_part) {
    global $link, $logger;

    $patient = getMappedPatient($deviceId);
    if (!$patient) {
        if (is_object($logger)) $logger->warn("No mapped patient for $deviceId");
        return;
    }

    if ($seq_part == 0) {
        $sql = "INSERT INTO t_patient_reading
            (f_patient_id, f_patient_name, f_device_id,
             f_ref_sys, f_ref_dia,
             LS_computed_sys, LS_computed_dia, glucose, Hb,
             temperature, f_pleth, f_ir,
             f_all_ir, f_all_status, f_all_pi, f_all_pr, f_all_spo2,
             f_seq_num, f_seq_part)
            VALUES (
             ".intval($patient["patientId"]).",
             '".mysqli_real_escape_string($link, $patient["patientName"])."',
             '".mysqli_real_escape_string($link, $deviceId)."',
             ".($payload["BPSystolic"] !== null ? intval($payload["BPSystolic"]) : "NULL").",
             ".($payload["BPDiastolic"] !== null ? intval($payload["BPDiastolic"]) : "NULL").",
             ".($payload["LS_computed_sys"] !== null ? intval($payload["LS_computed_sys"]) : "NULL").",
             ".($payload["LS_computed_dia"] !== null ? intval($payload["LS_computed_dia"]) : "NULL").",
             ".($payload["glucose"] !== null ? intval($payload["glucose"]) : "NULL").",
             ".($payload["Hb"] !== null ? floatval($payload["Hb"]) : "NULL").",
             ".($payload["temperature"] !== null ? floatval($payload["temperature"]) : "NULL").",
             ".($payload["pleth"] !== null ? "'".mysqli_real_escape_string($link, $payload["pleth"])."'" : "NULL").",
             ".($payload["irWave"] !== null ? "'".mysqli_real_escape_string($link, $payload["irWave"])."'" : "NULL").",
             ".($payload["allIr"] !== null ? "'".mysqli_real_escape_string($link, $payload["allIr"])."'" : "NULL").",
             ".($payload["allStatus"] !== null ? "'".mysqli_real_escape_string($link, $payload["allStatus"])."'" : "NULL").",
             ".($payload["allPi"] !== null ? "'".mysqli_real_escape_string($link, $payload["allPi"])."'" : "NULL").",
             ".($payload["allPr"] !== null ? "'".mysqli_real_escape_string($link, $payload["allPr"])."'" : "NULL").",
             ".($payload["allSpo2"] !== null ? "'".mysqli_real_escape_string($link, $payload["allSpo2"])."'" : "NULL").",
             ".intval($seq_num).",
             ".intval($seq_part)."
            )";
        $res = mysqli_query($link, $sql);
        if (!$res) {
            if (is_object($logger)) $logger->error("DB insert failed: ".mysqli_error($link));
        } else {
            if (is_object($logger)) $logger->info("Inserted reading for patient {$patient["patientId"]}");
        }
    } else {
        if (is_object($logger)) $logger->info("Skipping insert: seq_part > 0");
    }
}

function getMappedPatient($deviceId) {
    global $link;
    $safeId = mysqli_real_escape_string($link, strtoupper($deviceId));
    $sql = "SELECT f_patient_id, f_name
            FROM t_patient
            WHERE UPPER(f_device_id) = '$safeId'";
    $res = mysqli_query($link, $sql);
    if (!$res || mysqli_num_rows($res) == 0) return false;
    $row = mysqli_fetch_assoc($res);
    return [
        "patientId"   => $row["f_patient_id"],
        "patientName" => $row["f_name"]
    ];
}
?>
