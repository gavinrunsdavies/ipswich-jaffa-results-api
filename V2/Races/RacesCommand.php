<?php

namespace IpswichJAFFARunningClubAPI\V2\Races;

require_once 'RacesDataAccess.php';
require_once IPSWICH_JAFFA_API_PLUGIN_PATH . 'V2/BaseCommand.php';
require_once IPSWICH_JAFFA_API_PLUGIN_PATH . 'V2/DailyCache.php';
require_once IPSWICH_JAFFA_API_PLUGIN_PATH . 'V2/OpenAI/OpenAIClient.php';
require_once IPSWICH_JAFFA_API_PLUGIN_PATH . 'V2/Results/ResultsCommand.php';

use DateTime;
use IpswichJAFFARunningClubAPI\V2\BaseCommand as BaseCommand;
use IpswichJAFFARunningClubAPI\V2\OpenAI\OpenAIClient as OpenAIClient;
use IpswichJAFFARunningClubAPI\V2\Results\ResultsCommand as ResultsCommand;

class RacesCommand extends BaseCommand
{
	private $resultsCommand;

	public function __construct($db)
	{
		parent::__construct(new RacesDataAccess($db));

		$this->resultsCommand = new ResultsCommand($db);
	}

		private const SUMMARY_ALLOWED_TAGS = array(
		'p'      => array(),
		'ul'     => array(),
		'li'     => array(),
		'strong' => array(),
		'em'     => array(),
		'a'      => array('href' => array()),
	);

	public function saveRace($race)
	{
		return $this->dataAccess->insertRace($race);
	}

	public function getRaces(int $eventId, ?string $date)
	{
		return $this->dataAccess->getRaces($eventId, $date);
	}

	public function getRace(int $id)
	{
		return $this->dataAccess->getRace($id);
	}

	public function updateRace(int $raceId, string $field, string $value)
	{
		$response = $this->dataAccess->updateRace($raceId, $field, $value);

		if ($field == 'country_code' && $value != 'GB') {
			$this->dataAccess->updateRace($raceId, 'county', null);
			$response = $this->dataAccess->updateRace($raceId, 'area', null);
		}

		if ($field == "distance_id") {
			$results = $this->resultsCommand->getRaceResults($raceId);
     
        	for ($i = 0; $i < count($results); $i++) {
           
				$this->resultsCommand->updateResult($results[$i]->id, 'result', $results[$i]->result);
				// TODO - add error handling
			}
		}

		return $response;
	}

	public function deleteRace(int $raceId)
	{
		return $this->dataAccess->deleteRace($raceId, false);
	}

	public function getLatestRacesDetails(?int $count)
	{
		return $this->dataAccess->getLatestRacesDetails($count ?? 10);
	}

	public function getHistoricRaces(?string $date)
	{		
		 $data = getDailyCache('on-this-day-summary', function ($date) {
        	$rawData = $this->getHistoricRacesData($date);

			foreach ($rawData as &$row) {
			    // use the performance field (string like "3573.000")
			    $row->performance = $this->secondsToTimeString($row->performance ?? 0);
			}		

			$htmlSummary = $this->getAIGeneratedSummary($rawData);

			return $htmlSummary;
	    	},
			$date
		);
		
		return $data;		
	}

	public function getHistoricRacesData(?string $date)
	{
		$results = $this->dataAccess->getAllHistoricRaces($date);

		if (empty($results)) {
			return [];
		} elseif (count($results) > 20) {
			$results = $this->dataAccess->getTopHistoricRaces($date);
		}
		
		return $results;
	}

	private function getAIGeneratedSummary($raceResults)
	{
		$instruction = OpenAIClient::loadInstruction(IPSWICH_JAFFA_API_PLUGIN_PATH . 'V2/Races/race-report-instruction.txt');
		if (is_wp_error($instruction)) {
			return $instruction;
		}

		$resultsJson = wp_json_encode($raceResults);
		if ($resultsJson === false) {
			return new \WP_Error('open_ai_api_error', 'Unable to encode the race results.', array('status' => 500));
		}

		$content = (new OpenAIClient())->complete($instruction, $resultsJson, array('temperature' => 0.3));
		if (is_wp_error($content)) {
			return $content;
		}

		return array(
			'success' => true,
			'content' => OpenAIClient::sanitiseHtml($content, self::SUMMARY_ALLOWED_TAGS),
		);
	}

	/**
	 * Convert seconds (float|string) to human-readable time.
	 * - Keeps one decimal place for fractional seconds if non-zero.
	 * - < 3600s → m:ss(.d)
	 * - >= 3600s → h:mm:ss(.d)
	 *
	 * Examples:
	 *   3573.000  → "59:33"
	 *   3573.40   → "59:33.4"
	 *   3723.25   → "1:02:03.3"
	 *
	 * @param float|string $seconds
	 * @return string
	 */
	function secondsToTimeString($seconds) {
	    $sec = (float) $seconds;
	    if (!is_finite($sec) || $sec < 0) return '';
	
	    // Whole seconds + fractional remainder
	    $whole = floor($sec);
	    $frac = $sec - $whole;
	
	    $h = intdiv($whole, 3600);
	    $m = intdiv($whole % 3600, 60);
	    $s = $whole % 60;
	
	    // Format base string (no decimals yet)
	    if ($h > 0) {
	        $base = sprintf('%d:%02d:%02d', $h, $m, $s);
	    } else {
	        $base = sprintf('%d:%02d', $m, $s);
	    }
	
	    // Add decimal
	    if ($frac >= 0.01) {
	        $base .= sprintf('.%01d', (int) round($frac * 10));
	    }
	
	    return $base;
	}
}
