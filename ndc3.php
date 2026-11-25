<?php
/**
 * @file
 * Provides ExternalModule class for NDC3 module.
 */

namespace QHA\ndc3;

use Form;
use REDCap;

include_once(__DIR__ . "/classes/ActionTagHelper.php");
class ndc3 extends \ExternalModules\AbstractExternalModule
{

    protected $isSurvey=false;
    protected $taggedFields=array();
    protected $jsonFields=array();
    protected $Proj;
    protected $lang;
    protected $user_rights;
    protected $event_id;
    protected $record;
    protected $instrument;
    protected $repeat_instance;

    private $Tags = array('@WP');

    function redcap_data_entry_form($project_id, $record, $instrument, $event_id, $group_id, $repeat_instance) {
        $this->initHook($record, $instrument, $event_id, $repeat_instance);
        $this->pageTop();
    }

    function redcap_every_page_top() {
	
        $this->initializeJavascriptModuleObject();
    }

    function redcap_survey_page_top($project_id, $record, $instrument, $event_id, $group_id, $survey_hash, $response_id, $repeat_instance) {
        $this->initHook($record, $instrument, $event_id, $repeat_instance, true);
        $this->pageTop();
	?>
                <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
	<?php
    }

    protected function initHook($record, $instrument, $event_id, $repeat_instance, $isSurvey=false) {
        global $Proj, $lang, $user_rights;
        $this->Proj = $Proj;
        $this->lang = &$lang;
        $this->user_rights = &$user_rights;
        $this->record = $record;
        $this->instrument = $instrument;
        $this->event_id = $event_id;
        $this->repeat_instance = $repeat_instance;
        $this->isSurvey = $isSurvey;
    }

    protected function pageTop() {
        $this->getTaggedFields();
        $this->insertJS();
    }

    protected function getTaggedFields() {
        $this->taggedFields = ActionTagHelper::getActionTags($this->Tags);
        foreach ($this->taggedFields as $tag => $tagData) {
            foreach ($tagData as $field => $param_array) {
                if ($tag=="@WP") {
                    $this->taggedFields[$tag][$field] = json_decode($param_array[0],true);
                    $options = $this->getWPOptions($this->taggedFields[$tag][$field]);
                    //$this->taggedFields[$tag][$field]['options'] = $this->getCachedOptionsArray($this->taggedFields[$tag][$field]);
                    $this->taggedFields[$tag][$field]['wp'] = $options;
                    $this->taggedFields[$tag][$field]['wp_data'] = [];

                    foreach ($options as $row) {
                        // Flatten all nested fields
                        $flat = $this->flattenArray($row);

                        $this->taggedFields[$tag][$field]['wp_data'][] = $flat;
                    }

                    $optionsArray = [];

                    $valueKey = $this->taggedFields[$tag][$field]['value'];
                    $labelKey = $this->taggedFields[$tag][$field]['label'];

                    foreach ($this->taggedFields[$tag][$field]['wp_data'] as $row) {
                        $value = $this->resolveField($row, $valueKey);
                        $label = $this->resolveField($row, $labelKey);

                        if ($value !== null && $label !== null) {
                            $optionsArray[] = [
                                'id' => $value,
                                'text' => $label
                            ];
                        }
                    }
                    
                    usort($optionsArray, function ($a, $b) {
                        return strnatcasecmp($a['text'], $b['text']);
                    });

                    error_log("VALUE KEY: " . $this->taggedFields[$tag][$field]['value']);
                    error_log("LABEL KEY: " . $this->taggedFields[$tag][$field]['label']);

                    $this->taggedFields[$tag][$field]['options'] = $optionsArray;
                    error_log("OPTIONS FINAL: " . print_r($optionsArray, true));
                    $this->jsonFields = $this->taggedFields[$tag];
                }
            }
        }
    }

    /**
     * Recursively flatten a nested array using dot notation
     * Example: meta_box.program_id => 5305
     */
    private function flattenArray($array, $prefix = '') {
        $result = [];

        foreach ($array as $key => $value) {
            $newKey = $prefix ? $prefix . '.' . $key : $key;

            if (is_array($value)) {
                $result = array_merge($result, $this->flattenArray($value, $newKey));
            } else {
                $result[$newKey] = $value;
            }
        }

        return $result;
    }

    /**
     * Resolve a field name without requiring full path
     * Example:
     *   program_id → meta_box.program_id
     *   title → title.rendered
     */
    private function resolveField($flatRow, $fieldName) {
        // Exact match first
        if (isset($flatRow[$fieldName])) {
            return $flatRow[$fieldName];
        }

        // Try suffix match (e.g. "*.program_id")
        foreach ($flatRow as $key => $value) {
            if (str_ends_with($key, '.' . $fieldName)) {
                return $value;
            }
        }

        return null;
    }

    protected function insertJS() {
        
        if (defined('PAGE') && PAGE === 'ExternalModules/manager/ajax/list-hooks.php') {
            return;
        }

        ?>

        <script type='text/javascript'>
            $(document).ready(function() {
                var taggedFields = <?php print json_encode($this->jsonFields); ?>;
		Object.keys(taggedFields).forEach(fieldName => {
                    createSelectBox(fieldName, taggedFields[fieldName]['options']);
                });
            });

        function createSelectBox(fieldname, options) {
            const inputBox = $('input[name=' + fieldname + ']');
            inputBox.hide();

            const inputBoxId = $('input[name=' + fieldname + '_id]');

            // Create empty select
            const selectBox = document.createElement('select');
            selectBox.style.width = '100%';

            // add empty option (required for placeholder)
            const emptyOption = document.createElement('option');
            emptyOption.value = '';
            selectBox.appendChild(emptyOption);

            // Insert into DOM
            inputBox.after(selectBox);
            const $select = $(selectBox);

            // Initialize Select2 with DIRECT DATA
            $select.select2({
                data: options,
                placeholder: '-- Choose --',
                allowClear: true,
                width: 'resolve'
            });

            // Restore existing value
            if (inputBoxId.val()) {
                $select.val(inputBoxId.val()).trigger('change');
            }

            // Sync back to REDCap fields
            $select.on('change', function () {
                const selected = $select.select2('data')[0];

                if (selected) {
                    inputBox.val(selected.text);
                    inputBoxId.val(selected.id);
                } else {
                    inputBox.val('');
                    inputBoxId.val('');
                }

                inputBox.trigger('change');
                inputBoxId.trigger('change');
            });
        }

        </script>
        <?php
    }

    protected function getWPOptions($params) {

        $cacheKey = 'wp_cache_' . md5(json_encode($params));

        $cached = $this->getProjectSetting($cacheKey);

        if (!empty($cached)) {
            $cached = json_decode($cached, true);

            // 15 minute TTL
            if (
                isset($cached['cached_at']) &&
                (time() - $cached['cached_at']) < (15 * 60) &&
                isset($cached['data']) &&
                is_array($cached['data'])
            ) {
                return $cached['data'];
            }
        }
    
        $base_url = $this->getProjectSetting('wordpress-url') ?: 'http://wordpress';
        $base_url = rtrim($base_url, '/');

        if (isset($params['endpoint'])) {
            $endpoint = trim($params['endpoint']);
            $endpoint_parts = parse_url($endpoint);

            if (
                $endpoint === '' ||
                $endpoint_parts === false ||
                isset($endpoint_parts['scheme']) ||
                isset($endpoint_parts['host']) ||
                str_starts_with($endpoint, '//')
            ) {
                error_log('NDC3 WordPress lookup error: endpoint must be a path on the configured WordPress site.');
                return [];
            }

            $wp_url = $base_url . '/' . ltrim($endpoint, '/');
        } elseif (isset($params['entity'], $params['value'], $params['label'])) {
            $wp_url = $base_url . '/wp-json/wp/v2/' . $params['entity']
                . '?_fields=' . $params['value'] . ',' . $params['label']
                . '&per_page=100';
        } else {
            error_log('NDC3 WordPress lookup error: specify endpoint, or entity, value, and label.');
            return [];
        }

        if (isset($params['parameters']) && $params['parameters'] !== '') {
            $query_parameters = ltrim((string) $params['parameters'], '?&');
            if ($query_parameters !== '') {
                $wp_url .= (str_contains($wp_url, '?') ? '&' : '?') . $query_parameters;
            }
        }

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $wp_url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        $response = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curl_error = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            error_log('NDC3 WordPress lookup cURL error: ' . $curl_error);
            return [];
        }

        if ($http_code < 200 || $http_code >= 300) {
            error_log('NDC3 WordPress lookup returned HTTP status ' . $http_code . '.');
            return [];
        }

        $data = json_decode($response, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
            error_log('NDC3 WordPress lookup returned invalid JSON: ' . json_last_error_msg());
            return [];
        }

        foreach ($data as $row) {
            if (!is_array($row)) {
                error_log('NDC3 WordPress lookup must return a JSON array of objects.');
                return [];
            }
        }

        // Save to cache
        $this->setProjectSetting(
            $cacheKey,
            json_encode([
                'cached_at' => time(),
                'data' => $data
            ])
        );

        return $data;
    }

}
