import csv
import json
import os
import re

input_csv = r'C:\Users\saish\OneDrive\Attachments\Documents\PlatformIO\bpp\bp_flask\patient_data.csv'
output_dir = r'C:\Users\saish\OneDrive\Attachments\Documents\PlatformIO\bpp\bp_flask\uploads'

os.makedirs(output_dir, exist_ok=True)

def _clean_header(h: str) -> str:
    if h is None:
        return ""
    # strip surrounding quotes, whitespace, and embedded tabs
    return h.strip().strip('"').strip().replace('\t', '').strip()

def _safe_filename(name: str) -> str:
    if not name:
        name = 'unknown'
    # collapse whitespace and remove unsafe chars
    cleaned = re.sub(r'\s+', '_', name)
    cleaned = re.sub(r'[^0-9A-Za-z_\-\.]+', '_', cleaned)
    return cleaned[:200]

def _is_number(s: str) -> bool:
    try:
        float(s)
        return True
    except Exception:
        return False

with open(input_csv, newline='', encoding='utf-8') as csvfile:
    sample = csvfile.read(8192)
    csvfile.seek(0)
    # Try to detect delimiter; fallback to comma
    try:
        dialect = csv.Sniffer().sniff(sample, delimiters=',\t;')
        delim = dialect.delimiter
    except Exception:
        delim = ','

    reader = csv.reader(csvfile, delimiter=delim)

    # Read header and normalize
    try:
        raw_headers = next(reader)
    except StopIteration:
        raise SystemExit('CSV is empty')

    headers = [_clean_header(h) for h in raw_headers]

    # Find patient name column more flexibly
    patient_name_idx = None
    for i, h in enumerate(headers):
        if h and 'patient' in h.lower():
            patient_name_idx = i
            break
    if patient_name_idx is None:
        # fallback: assume first column
        patient_name_idx = 0

    pleth_indices = [i for i in range(len(headers)) if i != patient_name_idx]

    for row_num, row in enumerate(reader, start=2):
        # skip empty rows
        if not row or all((not cell or cell.strip() == '') for cell in row):
            continue

        # Normalize row length: pad with empty strings if needed
        if len(row) < len(headers):
            row = row + [''] * (len(headers) - len(row))

        raw_name = row[patient_name_idx]
        patient_name = _clean_header(raw_name)
        # collect numeric pleth values only
        pleth_values = []
        for i in pleth_indices:
            if i < len(row):
                cell = str(row[i]).strip()
                # remove stray quotes/tabs
                cell = cell.strip('"').replace('\t', '')
                if _is_number(cell):
                    # store as int when possible
                    val = float(cell)
                    if val.is_integer():
                        pleth_values.append(int(val))
                    else:
                        pleth_values.append(val)

        data = {'patient_name': patient_name, 'Pleth': pleth_values}

        # Clean filename and write
        safe_name = _safe_filename(patient_name)
        if not safe_name:
            safe_name = f'patient_row_{row_num}'
        output_json = os.path.join(output_dir, f"{safe_name}.json")
        try:
            with open(output_json, 'w', encoding='utf-8') as jsonfile:
                json.dump(data, jsonfile, ensure_ascii=False, indent=2)
        except Exception as e:
            print(f"Failed to write {output_json}: {e}")