import os
import json
import time
import numpy as np
from flask import Flask, request, jsonify, render_template, send_from_directory, abort
from predict_model import predict_bp
from predict_hbglu_server import predict_hb_glucose

app = Flask(__name__, template_folder='templates')
BP_MODEL_DIR = "model"
RESULTS = []
HB_SCALER = None
HB_MODEL = None
GLU_MODEL = None

# Directory to persist received uploads for download via frontend
UPLOADS_DIR = os.path.join(os.path.dirname(__file__), 'uploads')
os.makedirs(UPLOADS_DIR, exist_ok=True)

@app.route("/api/upload", methods=["POST"])
def upload():
    try:
        parsed_data = request.get_json(force=True)
        if not parsed_data:
            return jsonify({"status": "ERROR", "message": "Empty or invalid JSON input", "data": None}), 400

        # --- Input validation: Only require DeviceID, dev_id, Pleth, PRAllData. Accept extra fields. ---
        errors = []
        print("DEBUG: parsed_data keys:", list(parsed_data.keys()))
        print("DEBUG: DeviceID:", parsed_data.get("DeviceID"))
        print("DEBUG: dev_id:", parsed_data.get("dev_id"))
        print("DEBUG: hr:", parsed_data.get("hr"))
        print("DEBUG: spo2:", parsed_data.get("spo2"))
        device_id = parsed_data.get("DeviceID") or parsed_data.get("dev_id")
        print("DEBUG: device_id used:", device_id)
        if not device_id:
            errors.append("Missing or empty DeviceID or dev_id")
        if "Pleth" not in parsed_data or not isinstance(parsed_data["Pleth"], list) or len(parsed_data["Pleth"]) < 3600:
            errors.append("Pleth array missing or too short (need at least 3600 values)")
        if "PRAllData" not in parsed_data or not isinstance(parsed_data["PRAllData"], list) or len(parsed_data["PRAllData"]) < 30:
            errors.append("PRAllData array missing or too short (need at least 30 values)")

        if errors:
            error_message = "; ".join(errors)
            print(f"Input validation errors: {error_message}")
            return jsonify({
                "status": "ERROR",
                "message": error_message,
                "data": None
            }), 400

        # --- Downsample Pleth if device ID starts with BMW (200Hz -> 120Hz) ---
        pleth = parsed_data.get("Pleth")
        if pleth and isinstance(pleth, list) and str(device_id).startswith("BMW"):
            original_len = len(pleth)
            duration_sec = original_len / 200
            target_len = int(duration_sec * 120)
            if original_len > 0 and target_len > 0:
                x_old = np.linspace(0, duration_sec, original_len, endpoint=False)
                x_new = np.linspace(0, duration_sec, target_len, endpoint=False)
                pleth_120hz = np.interp(x_new, x_old, pleth)
                parsed_data["Pleth"] = pleth_120hz.tolist()

        epoch = parsed_data.get("epoch")
        try:
            epoch = int(epoch)
        except Exception:
            epoch = None
        if not isinstance(epoch, int) or epoch < 1000000000:
            epoch = int(time.time()) + 10
        else:
            epoch = epoch + 10
        parsed_data["epoch"] = epoch

        bp_prediction_output = predict_bp(parsed_data.get("Pleth"), parsed_data.get("PRAllData"), BP_MODEL_DIR)

        predicted_sbp = None
        predicted_dbp = None
        predicted_bp_category = "N/A"
        bp_prediction_message = "Prediction failed"

        if isinstance(bp_prediction_output, dict):
            predicted_sbp = bp_prediction_output["predicted_sbp"]
            predicted_dbp = bp_prediction_output["predicted_dbp"]
            predicted_bp_category = bp_prediction_output["predicted_category"]
            bp_prediction_message = "Prediction successful"
        else:
            bp_prediction_message = bp_prediction_output

        sbp_actual = parsed_data.get("Actual_SBP")
        dbp_actual = parsed_data.get("Actual_DBP")

        hb, glu, hbglu_status = predict_hb_glucose(parsed_data, HB_SCALER, HB_MODEL, GLU_MODEL)

        RESULTS.insert(0, {
            "timestamp": parsed_data.get("formatted_time", "-"),
            "device": parsed_data.get("dev_id", "-"),
            "patient": parsed_data.get("name", "Unknown"),
            "ref_bp": f"{sbp_actual}/{dbp_actual}" if sbp_actual and dbp_actual else "-",
            "spo2": parsed_data.get("spo2", "-"),
            "bpm": parsed_data.get("hr", "-"),
            "computed_bp": f"{predicted_sbp}/{predicted_dbp}" if predicted_sbp is not None else "-",
            "ls_computed_bp": f"{predicted_sbp}/{predicted_dbp}" if predicted_sbp is not None else "-",
            "ls_hb": round(hb, 1) if hb is not None else "-",
            "ls_glucose": round(glu, 1) if glu is not None else "-"
        })

        payload = {
            "Spo2Data": [parsed_data.get("spo2")],
            "PulseRate": [parsed_data.get("hr")],
            "EpochTime": [epoch],
            "Pleth": parsed_data.get("Pleth"),
            "BLEDeviceID": device_id,
            "SPO2Error": 0,
            "PlethCnt": len(parsed_data.get("Pleth", [])) if parsed_data.get("Pleth") else 0,
            "BPsystolic": round(predicted_sbp, 1) if predicted_sbp is not None else None,
            "BPDiastolic": round(predicted_dbp, 1) if predicted_dbp is not None else None,
            "DeviceName": device_id,
            "DeviceMACAddress": device_id if device_id else "N/A",
            "BLEGatewayName": "N/A",
            "BLEGatewayFWVersion": "N/A",
            "BLEDeviceBatteryInfo": parsed_data.get("batt_soc", 0),
            "SPO2CycleDuration": "N/A",
            "BPCycleDuration": "N/A",
            "SPO2ErrMsg": "Valid Measurement",
            "BPErrMsg": bp_prediction_message
        }


        # If you want to send to Ubiqvue, uncomment the next line and define send_to_ubiqvue
        # send_to_ubiqvue(payload)

        # Save the incoming parsed_data to a file so it can be downloaded via frontend later
        try:
            filename = f"upload_{int(time.time())}.json"
            filepath = os.path.join(UPLOADS_DIR, filename)
            with open(filepath, 'w', encoding='utf-8') as f:
                json.dump(parsed_data, f, ensure_ascii=False, indent=2)
        except Exception:
            # don't block the response if saving fails
            pass

        return jsonify({
            "status": "OK",
            "message": bp_prediction_message,
            "version": "0.0.0.1",
            "data": {
                "DeviceID": device_id if device_id else "",
                "Actual_SBP": sbp_actual,
                "Actual_DBP": dbp_actual,
                "Pred_SBP": round(predicted_sbp, 1) if predicted_sbp is not None else None,
                "Pred_DBP": round(predicted_dbp, 1) if predicted_dbp is not None else None,
                "Pred_Hb": round(hb, 1) if hb is not None else None,
                "Pred_Glucose": round(glu, 1) if glu is not None else None,
                "BP_Status": predicted_bp_category,
                "HbGlu_Status": hbglu_status,
                "temperature": parsed_data.get("temperature", None)
            }
        })

    except Exception as e:
        import traceback
        traceback.print_exc()
        return jsonify({"status": "ERROR", "message": str(e), "data": None}), 500

if __name__ == "__main__":
    app.run(host="0.0.0.0", port=5000, debug=True)


@app.route('/uploads')
def uploads_index():
    # List saved upload files and show a simple download page
    files = []
    try:
        for f in sorted(os.listdir(UPLOADS_DIR), reverse=True):
            if f.endswith('.json'):
                path = os.path.join(UPLOADS_DIR, f)
                files.append({'name': f, 'size': os.path.getsize(path)})
    except Exception:
        files = []
    return render_template('uploads.html', files=files)


@app.route('/downloads/<path:filename>')
def download_file(filename):
    safe_path = os.path.join(UPLOADS_DIR, filename)
    if not os.path.isfile(safe_path):
        abort(404)
    return send_from_directory(UPLOADS_DIR, filename, as_attachment=True)
