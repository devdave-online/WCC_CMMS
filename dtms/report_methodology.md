# DTMS Maintenance Report Methodology

This document outlines the standard reporting format, data filtering rules, and algorithms used to generate the Monthly Maintenance Report. The goal of this methodology is to strip away administrative errors, handle concurrent breakdowns, and output the absolute **True Plant Downtime**.

## 1. Data Filtering & Exclusion Rules

To ensure the KPIs reflect true equipment malfunctions, the raw `active_tickets` database is filtered in three layers:

### Layer A: Genuine Failure Filtering (SQL)
Routine maintenance and setups do not count against plant MTBF. We exclude them at the SQL level:
```sql
t.fault_desc NOT LIKE '%SCHIMB%' AND 
t.fault_desc NOT LIKE '%CHO%' AND 
t.fault_desc NOT LIKE '%CHANGE%' AND 
t.fault_desc NOT LIKE '%SETUP%'
```

### Layer B: Outlier Pruning (PHP)
Tickets left open maliciously or accidentally by technicians (e.g., over a weekend) inflate wait times. We discard any ticket with a total lifetime exceeding **300 minutes**.
```php
if ($ticket['lifetime'] > 300) { continue; } // Discard anomalous outliers
```

### Layer C: Manual Exclusions
Specific corrupted or test tickets (e.g., `152725`, `TK-WEB-260721-203014`) are hard-coded out of the `IN` clause to prevent data skewing.

---

## 2. The Core Algorithms

The standard "sum" of all ticket durations is severely flawed due to **concurrent machine failures** and **off-shift hours**. We solve this using two programmatic filters.

### Algorithm A: Interval Merging (Concurrency)
If Machine A and Machine B break at the same time, the plant is only penalized for the elapsed clock time, not 2x the time. 
* All ticket start/end times are converted to UNIX timestamps.
* The intervals are sorted chronologically and overlapping times are merged into single blocks.

### Algorithm B: Shift Intersection (Off-Hours)
* **Standard Shift Config:** Monday - Friday, 06:00 to 22:00.
* Every merged interval is clipped against this schedule. Any downtime that bleeds into the night or over the weekend is discarded. Only time the plant is scheduled to be running is counted.

---

## 3. KPI Definitions

The report operates on a standard **2x4 Metric Matrix**:

1. **Total Tickets:** Every single ticket logged in the DB for the month.
2. **Excluded (CHO & Outliers):** The sum of Layer A + Layer B exclusions.
3. **Genuine Failures:** The base count of valid malfunction tickets.
4. **Plant MTBF:** `Total Planned Working Minutes (e.g. 19,200) / Genuine Failures`
5. **Assumed Shift:** The hard-coded intersection block (M-F, 06:00 - 22:00).
6. **Average MTTR:** `Sum of all (action_end - action_start) / Genuine Failures`
7. **Avg Ticket Life:** `Sum of all (action_end - report_time) / Genuine Failures`
8. **True Wrench Time:** Total hands-on repair time, shifted and merged for overlaps.

> **Wrench Time vs. Plant Downtime:** When True Wrench Time is higher than True Plant Downtime, it indicates your maintenance team is successfully performing concurrent repairs on multiple machines simultaneously.

---

## 4. UI / Report Structure

The generated output is a static, transferable HTML file containing:
* **Chart.js Doughnut Chart:** Breaking down Genuine Failures by `fault_type`.
* **AI Performance Overview:** A dynamic text block summarizing the gap between Wrench Time and Downtime, outlining top issues, and providing actionable insights.
* **Detailed Ledger:** A sortable, searchable HTML table. 
* **Accordion Rows:** Clicking any row in the ledger reveals the `root_cause`, `action_taken`, `parts_used`, and `tech_name`.

*Note: The generated `july_report.html` is fully self-contained. The PHP script bakes all database queries directly into the HTML, meaning the file can be emailed and opened natively in any browser without requiring XAMPP or database access.*
