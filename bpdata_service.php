<?php
session_start();
include("dbcon.php");
include("initlog.php");
include("config.php");
include("localeUtils.php");
header("Content-Type: application/json");

$command = $_GET['action'] ?? $_POST['action'] ?? '';
$logger->info("action=[".$command."]");

// ------------------------- COMMAND HANDLERS -------------------------
if ($command == "patients") {
    echo json_encode(getPatientList());
    return;
}

if ($command == "pleth") {
    try {
        echo json_encode(getPlethData());
        return;
    } catch(Exception $e) {
        $logger->error("GetPlethData Error: ".$e->getMessage());
    }
}

if ($command == "plethChartData") {
    echo json_encode(getPlethChartData($_GET['dataId']));
    return;
}

if ($command == "irChartData") {
    echo json_encode(getIRChartData($_GET['dataId']));
    return;
}

if ($command == "updateRefBP") {
    $patientId = $_POST['patientId'];
    $sys = $_POST['sys'];
    $dia = $_POST['dia'];
    $resp = updateRefBP($patientId, $sys, $dia);
    if ($resp == false) { http_response_code (400); return; }
    echo json_encode($resp);
}

if ($command == "updateComputedBP") {
    $patientId = $_POST['patientId'];
    $sys = $_POST['sys'];
    $dia = $_POST['dia'];
    $resp = updateComputedBP($patientId, $sys, $dia);
    if ($resp == false) { http_response_code (400); return; }
    echo json_encode($resp);
}

if ($command == "updateDevice") {
    $patientId = $_POST['patientId'];
    $deviceId = $_POST['deviceId'];
    $resp = updateDevice($patientId, $deviceId);
    if ($resp == false) { http_response_code (400); return; }
    echo json_encode($resp);
    return;
}

if ($command == "comments") {
    echo json_encode(getPlethComments($_GET['dataId']));
    return;
}

if ($command == "addPatient") {
    echo json_encode(addPatient($_POST['name'], $_POST['age'], $_POST['gender']));
    return;
}

if ($command == "authenticate") {
    $user = $_POST['userId'];
    $passwd = $_POST['password'];
    $resp = authenticateUser($user, $passwd);
    if ($resp == false) { http_response_code (400); return; }
    echo json_encode($resp);
    return;
}

/* ======================================================================== */

function getPatientList () {
    global $link;
    $sqlquery = "SELECT f_patient_id,f_name,f_age,f_gender,f_device_id,f_ref_sys,f_ref_dia,
                        DATE_FORMAT(f_ref_timestamp, '%d/%m/%y %H:%i') as refTs,
                        f_computed_sys,f_computed_dia,
                        DATE_FORMAT(f_computed_timestamp, '%d/%m/%y %H:%i') as computedTs,
                        (unix_timestamp(current_timestamp)-unix_timestamp(f_ref_timestamp)) as timediff
                 FROM t_patient ORDER BY f_computed_timestamp DESC";
    $patientList = [];
    $result = mysqli_query($link, $sqlquery);
    while($row = mysqli_fetch_assoc($result)) {
        $patientList[] = [
            'patientId'     => $row['f_patient_id'],
            'patientName'   => $row['f_name'],
            'patientAttr'   => $row['f_gender']."-".$row['f_age'],
            'deviceId'      => $row['f_device_id'],
            'refSys'        => $row['f_ref_sys'],
            'refDia'        => $row['f_ref_dia'],
            'refBP'         => getBpString($row['f_ref_sys'],$row['f_ref_dia']),
            'refTs'         => $row['refTs'],
            'computedSys'   => $row['f_computed_sys'],
            'computedDia'   => $row['f_computed_dia'],
            'computedBP'    => getBpString($row['f_computed_sys'],$row['f_computed_dia']),
            'computedTs'    => $row['computedTs'],
            'timediff'      => $row['timediff']
        ];
    }
    return $patientList;
}

function getPlethData () {
    global $link;
    $sqlquery = "SELECT f_data_id,
                        DATE_FORMAT(f_timestamp, '%d/%m/%y %H:%i') as sentTs,
                        f_device_id, f_patient_id, f_patient_name,
                        f_ref_sys, f_ref_dia,
                        DATE_FORMAT(f_ref_timestamp, '%d/%m/%y %H:%i') as refTs,
                        f_spo2, f_bpm, temperature,
                        f_pleth, f_ir, f_all_ir, f_all_status, f_all_pi, f_all_pr, f_all_spo2,
                        f_computed_sys, f_computed_dia, f_computed_status,
                        DATE_FORMAT(f_computed_timestamp, '%H:%i') as computedTs,
                        LS_computed_sys, LS_computed_dia, glucose, Hb
                 FROM t_patient_reading
                 ORDER BY f_data_id DESC
                 LIMIT 500";
    $plethList = [];
    $result = mysqli_query($link, $sqlquery);
    while($row = mysqli_fetch_assoc($result)) {
        $plethList[] = [
            'dataId'            => $row['f_data_id'],
            'timestamp'         => $row['sentTs'],
            'deviceId'          => $row['f_device_id'],
            'patientId'         => $row['f_patient_id'],
            'patientName'       => $row['f_patient_name'],
            'refSys'            => $row['f_ref_sys'],
            'refDia'            => $row['f_ref_dia'],
            'refBP'             => getBpString($row['f_ref_sys'],$row['f_ref_dia']),
            'refTs'             => $row['refTs'],
            'spo2'              => $row['f_spo2'],
            'bpm'               => $row['f_bpm'],
            'temperature'       => $row['temperature'],
            'pleth'             => $row['f_pleth'],
            'irWave'            => $row['f_ir'],
            'allIr'             => $row['f_all_ir'],
            'allStatus'         => $row['f_all_status'],
            'allPi'             => $row['f_all_pi'],
            'allPr'             => $row['f_all_pr'],
            'allSpo2'           => $row['f_all_spo2'],
            'computedSys'       => $row['f_computed_sys'],
            'computedDia'       => $row['f_computed_dia'],
            'computedBP'        => getBpString($row['f_computed_sys'], $row['f_computed_dia']),
            'computedBPStatus'  => $row['f_computed_status'],
            'receivedTs'        => $row['computedTs'],
            'LS_computed_sys'   => $row['LS_computed_sys'],
            'LS_computed_dia'   => $row['LS_computed_dia'],
            'glucose'           => $row['glucose'],
            'Hb'                => $row['Hb']
        ];
    }
    return $plethList;
}

function getPlethChartData ($dataId) {
    global $link;
    $res = mysqli_query($link,"SELECT f_pleth FROM t_patient_reading WHERE f_data_id=$dataId");
    if ($row = mysqli_fetch_assoc($res)) return array_map('intval', explode(',', $row['f_pleth']));
    return [];
}

function getIRChartData ($dataId) {
    global $link;
    $res = mysqli_query($link,"SELECT f_ir FROM t_patient_reading WHERE f_data_id=$dataId");
    if ($row = mysqli_fetch_assoc($res)) return array_map('intval', explode(',', $row['f_ir']));
    return [];
}

function getBpString ($sys, $dia) {
    if (!isset($sys)) return "";
    return $sys."/".$dia;
}

function getPlethComments ($dataId) {
    global $link;
    $res = mysqli_query($link,"SELECT f_comments FROM t_patient_reading WHERE f_data_id=$dataId");
    if ($row = mysqli_fetch_assoc($res)) return ['comments'=>$row['f_comments']];
    return [];
}

function addPatient ($name, $age, $gender) {
    global $link;
    mysqli_query($link,"INSERT INTO t_patient (f_name,f_age,f_gender) VALUES ('$name',$age,'$gender')");
    return ['status'=>'SUCCESS'];
}

function authenticateUser($userId, $password) {
    global $link;
    $res = mysqli_query($link,"SELECT * FROM t_user WHERE f_user_id='$userId' AND f_password='$password'");
    if ($row = mysqli_fetch_assoc($res)) {
        $_SESSION['login_id'] = $userId;
        $_SESSION['user_type'] = $row['f_role'];
        $_SESSION['tz'] = $row['f_timezone'];
        $_SESSION['locale'] = $row['f_locale'];
        return ['userId'=>$userId,'role'=>$row['f_role'],'token'=>$row['f_app_token'],'tz'=>$row['f_timezone'],'locale'=>$row['f_locale']];
    }
    return false;
}
?>


