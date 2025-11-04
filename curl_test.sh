curl -X POST "https://vitals.api.lifesigns.us/api/v1/data" \
  -H "Content-Type: application/json" \
  -d '{
    "deviceID": "LSBMW12",
    "epochTime": 1718000000,
    "seqNum": 1,
    "seqPart": 1,
    "bp": {
      "bpSystolic": 120,
      "bpDiastolic": 80,
      "map": 93,
      "bpError": 0,
      "bpErrorMsg": ""
    },
    "spo2": {
      "spo2": 98,
      "pulseRate": 75,
      "spo2Error": 0,q
      "spo2ErrorMsg": ""
    },
    "pleth": {
      "plethWave": [1,2,3,4,5,6,7,8,9,10]
    }
  }' \
  -w "\nHTTP Response Code: %{http_code}\n"

# Save this file and run the following command in your terminal:
# sh curl_test.sh
