# Predictive Analysis: Model training and testing, integration, visualisation

**Wakana Sasaki**, CancerInsight (BIOM9450 Major Project)

> The model is **decision support only, not a diagnosis**. It was evaluated on held-out TCGA research patients and is **not clinically validated**.

## Requirements

- macOS with MAMP
- PHP 8 (command line)
- A browser (tested in Safari)
- To retrain the model: Python 3 with pandas, numpy, scikit-learn and matplotlib

## Tools used

| Tool | Purpose | Common elements used |
| --- | --- | --- |
| pandas | Load the data files and build tables | `read_csv`, `.T`, `DataFrame`, `value_counts` |
| numpy | Maths on lists of numbers: average, spread, threshold range | `np.mean`, `np.std`, `np.arange` |
| scikit-learn | Split the data, choose genes, train models and score them | `sklearn.model_selection`, `sklearn.dummy`, `sklearn.linear_model`, `sklearn.ensemble`, `sklearn.metrics` |
| matplotlib | Draw the confusion matrix | `confusion_matrix.png` |
| json / math (built into Python) | Save `model.json` / `model_metrics.json` and check predictions by hand | `json.dump`, `math.exp` |

## Pages

| Page | Who | Information |
| --- | --- | --- |
| `researcher-dashboard.php` | Researcher | Mutations in selected genes: number of patients with a mutation in each picked gene, split by cancer type; cancer types can be switched on and off |
| `model-performance.php` | Researcher | How the model was tested: headline results, confusion matrix, per-type results, 5-fold cross-validation, fold mix, ROC curves |
| `research-prediction.php?id=N` | Researcher | One saved prediction: probability for each cancer type with the 60% confidence threshold, genes behind the call, low-confidence warning, limitations |

## Data

TCGA mutation data (2,000-sample package): a 0/1 table of genes by samples (1 = gene mutated), plus each sample's cancer type. Six cancer types were used: **Breast, Colorectal** (colon + rectum merged, as their mutation profiles are very similar), **Melanoma, Glioma, Thyroid, Kidney**; 713 patients in total.

![Number of patients in each group, and cancer types in the test set](readme-images/split-counts.png)

## Model and training (`ml/train_mutations.py`)

| Step | Details |
| --- | --- |
| Split | 70% train (499), 15% validation (107), 15% test (107), stratified by cancer type, `random_state=42` |
| Gene selection | Genes mutated in fewer than 5 training patients removed (20,471 → 11,861); top 200 ranked by the chi-squared test; training patients only, to avoid leakage |
| Models | Baseline (always the most common type), logistic regression (`class_weight="balanced"`), random forest (300 trees) |
| Choice | Logistic regression: best on validation (0.80 vs 0.74) and in cross-validation, and explainable (one weight per gene per cancer type) |
| Outputs | `ml/model.json` (200 genes, weights, bias, threshold) and `ml/model_metrics.json` (all results for the website) |

## Results

| Measure | Result |
| --- | --- |
| Accuracy | 0.78 (baseline 0.31) |
| Macro F1 | 0.78 |
| Stratified 5-fold cross-validation (macro F1) | 0.75 ± 0.03 (random forest 0.72) |
| Average AUC (one-vs-rest) | 0.94 (Breast 0.89 to Thyroid 0.99) |
| Confidence threshold (chosen on validation) | 0.6: 72 of 107 test patients above it, 88% correct; 35 flagged as uncertain, 57% correct |

![Confusion matrix on the test set: counts and % of each true type](readme-images/confusion-matrix-final.png)

![Training output: confusion matrix, cross-validation, threshold, AUC and example predictions](readme-images/training-output.png)

| Cancer type | n | Recall | Precision | Specificity | F1 |
| --- | --- | --- | --- | --- | --- |
| Breast | 33 | 0.82 | 0.69 | 0.84 | 0.75 |
| Colorectal | 19 | 0.68 | 0.76 | 0.95 | 0.72 |
| Glioma | 16 | 0.88 | 0.78 | 0.96 | 0.82 |
| Kidney | 11 | 0.73 | 0.89 | 0.99 | 0.80 |
| Melanoma | 13 | 0.54 | 1.00 | 1.00 | 0.70 |
| Thyroid | 15 | 0.93 | 0.82 | 0.97 | 0.88 |

## Key findings

- **One test split is not reliable on its own.** After renaming the cancer types (e.g. BRCA to Breast), test accuracy printed 0.78 instead of 0.73 with the same model. Renaming changed the alphabetical order of the cancer types, which `train_test_split` uses when it shuffles, so different patients ended up in the test set. The score moved by about 5% just from which patients landed in the test set, which is why stratified cross-validation was added.

  ![The very first confusion matrix (accuracy 73%), before renaming](readme-images/confusion-matrix-first.png)

- **Breast acts as the default guess** (lowest specificity, 0.84). **Melanoma** is never wrongly predicted (precision 1.00), but half of melanoma patients are missed (recall 0.54).
- **AUC is higher than accuracy** because the right type often scores highly without being the top answer, which is why the full probability chart is shown, not only the winner.
- **The threshold does not change any prediction**; it only flags the ones the model is unsure about.

## Integration with the website

| File | Role |
| --- | --- |
| `includes/predictor.php` | Runs the model in PHP with the same maths as Python (0/1 genes, score = bias + weights, softmax). Checked: APC/KRAS/TP53 gives Colorectal 0.92 in both |
| `includes/save-prediction.php` | `run_and_save_prediction()`: checks AI consent on the server, gets the patient's mutations, runs the model, and saves `predictions`, `prediction_results` and `prediction_mutations` in one transaction (all rows or none) |
| `includes/prediction-view.php` | Loads a saved prediction for display (only for consenting patients) |
| `public/pages/js/*.js` | Chart.js charts: data passed from PHP in a JSON block, tables kept as a fallback |

Model version saved with each prediction: `logreg-mutations-v1`.

## Retraining the model

1. Put the TCGA files (`mutation_presence_2000.tsv.gz`, `selected_samples.csv`) in one folder and open a terminal there.
2. Run `python3 path/to/ml/train_mutations.py`
3. Copy the new `model.json` and `model_metrics.json` into the project's `ml/` folder.
4. Change `MODEL_VERSION` in `includes/save-prediction.php`.

The website only reads the copied JSON files, so a change to the training script appears on the site only after steps 2 and 3.

## Security and error handling

| Risk | How it is handled |
| --- | --- |
| SQL injection | Every query uses PDO prepared statements with `?` placeholders |
| Tampered input | Gene names from the URL are checked against an allowed list (`array_intersect`) |
| Cross-site scripting | All text printed with `e()` (`htmlspecialchars`); numbers forced with `(int)` / `(float)`; chart data encoded with `JSON_HEX_TAG \| JSON_HEX_AMP` so it cannot break the HTML or JavaScript |
| Consent | The model only runs, and researchers only see a prediction, when the patient has consented |
| Failures | A database error, missing results file or missing model shows a friendly message and the rest of the page still loads; errors go to `error_log`, never to the user |
| Accessibility | Every chart has a text description (`role="img"`, `aria-label`) and a table with the same numbers |

## Testing

All 25 tests passed. Tested locally (MAMP + `php -S localhost:8000 -t public/pages`) in Safari on macOS.

| Area | Test | Expected | Result |
| --- | --- | --- | --- |
| Security | `&genes[]=HACKED` in the dashboard URL | Ignored; only real genes shown | Pass |
| Security | `&genes[]=' OR 1=1--` in the URL | Ignored by the allowed list; no SQL error | Pass |
| Security | Run the model for a patient without AI consent | Refused; nothing saved | Pass |
| Security | Open `research-prediction.php?id=999` | "This prediction isn't available" | Pass |
| Database | MySQL stopped, open the researcher dashboard | Friendly message; page still loads | Pass |
| Database | Run the model for patient 99999 | "Patient not found" | Pass |
| Database | Saving fails halfway | Transaction rolled back; nothing half-saved | Pass |
| Errors | Rename `ml/model_metrics.json` to `x.json` | "Test results aren't available yet"; rest of page fine | Pass |
| Errors | Rename `ml/model.json` to `x.json` | "The prediction model is not available right now" | Pass |
| Charts | Switch cancer types off and on | Bars hide and return without reloading | Pass |
| Charts | Switch every type off | "Select at least one cancer type" | Pass |
| Charts | Chart.js fails to load | Charts gone; tables and diagram still show | Pass |
| Charts | Bar colours match legend dots | Each cancer type has its own colour | Pass |
| Browser | All charts in Safari | All charts draw | Pass (after switching chart colours to hex values) |
| Charts | Model performance page | 4 charts drawn | Pass |
| Charts | Stratified fold diagram | Score block moves one step each round | Pass |
| ML | PHP prediction for APC/KRAS/TP53 | Colorectal 0.92, same as Python | Pass |
| ML | PHP predictions for IDH1/ATRX/TP53 and BRAF | Glioma 0.92; Thyroid 0.93, same as Python | Pass |
| ML | AUC values | All above 0.5 | Pass |
| ML | Results file matches the page | No PHP warnings | Pass |
| ML | Specificity calculation | Matches hand calculation | Pass |
| Prediction | Open a saved prediction | Top type, %, model version, both charts | Pass |
| Prediction | Prediction below 60% (patient 3, Breast 47%) | Yellow "Low confidence" warning | Pass |
| Prediction | Prediction at or above 60% (patient 557, Melanoma 61%) | No warning; limitations box still shown | Pass |
| Setup | Landing page with `-t public/pages` | Styled page | Pass |

### Boundary test: prediction just above the threshold

A glioma-related patient (IDH1 mutation) was given AI consent and a prediction was saved: **Melanoma 61%**. Because 61% is just above the 60% threshold, this checks the boundary of the rule `$confidence < $threshold`: the yellow "Low confidence" box does not appear, the grey decision-support box still shows, and in the probability chart the Melanoma bar goes just past the dashed 60% line.

![Finding patients with an IDH1 mutation](readme-images/p3-find-idh1-patients.png)

![Giving patient 557 AI consent](readme-images/p3-give-consent.png)

![Saving the prediction: saved #5 Melanoma 61%](readme-images/p3-save-prediction.png)

![Prediction page: Melanoma (61%), no low-confidence warning](readme-images/p3-prediction-page.png)

![Probability chart with the 60% threshold line, and the genes behind the call](readme-images/p3-prediction-charts.png)

## Limitations and known issues

| Issue | Details |
| --- | --- |
| Model | Only 107 test patients (11 Kidney), so per-type results can move by about 9% per patient; only 6 cancer types, so any other cancer is forced into one of them; mutations only (mutated or not, without which mutation or its allele frequency); TCGA research data, not clinically validated. Most patients in the database were also used for training, so predictions for them look better than the honest test result |
| Chart colours in Safari | Reading cancer colours from CSS variables at runtime gave grey or missing bars (a Safari colour-format issue was suspected but not confirmed). The charts now use the same hex values as `app.css`; if a colour changes in `app.css`, it must also be changed in the chart scripts |
| Harmless console message | A 404 for `chart.umd.js.map`, an optional debugging file. Charts work without it |
| Consent check | The code currently checks a temporary `patients.ai_consent` column; it will be switched to the team's `patient_consents` table (latest `ai_processing` record = granted; `research` consent for researcher pages) |
| Not yet implemented | Uploading a tab-delimited mutation file for a new patient, and the researcher charts that need clinician assessments, report status and feedback data |
