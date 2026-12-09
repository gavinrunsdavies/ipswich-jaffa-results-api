<?php

namespace IpswichJAFFARunningClubAPI\V2\Meetings;

require_once IPSWICH_JAFFA_API_PLUGIN_PATH . 'V2/BaseCommand.php';
require_once 'MeetingsDataAccess.php';
require_once 'Meeting.class.php';
require_once IPSWICH_JAFFA_API_PLUGIN_PATH . 'V2/Records/RecordsCommand.php';
require_once IPSWICH_JAFFA_API_PLUGIN_PATH . 'V2/Results/ResultsCommand.php';
require_once IPSWICH_JAFFA_API_PLUGIN_PATH . 'V2/OpenAI/OpenAIClient.php';

use IpswichJAFFARunningClubAPI\V2\BaseCommand as BaseCommand;
use IpswichJAFFARunningClubAPI\V2\Meetings\Meeting as Meeting;
use IpswichJAFFARunningClubAPI\V2\OpenAI\OpenAIClient as OpenAIClient;
use IpswichJAFFARunningClubAPI\V2\Races\RacesCommand as RacesCommand;
use IpswichJAFFARunningClubAPI\V2\Records\RecordsCommand as RecordsCommand;
use IpswichJAFFARunningClubAPI\V2\Results\ResultsCommand as ResultsCommand;

class MeetingsCommand extends BaseCommand
{
	private $racesCommand;
	private $recordsCommand;
	private $resultsCommand;
	private $openAI;

	public function __construct($db)
	{
		parent::__construct(new MeetingsDataAccess($db));

		$this->racesCommand = new RacesCommand($db);
		$this->recordsCommand = new RecordsCommand($db);
		$this->resultsCommand = new ResultsCommand($db);
		$this->openAI = new OpenAIClient();
	}

	// Only these tags may appear in a stored/returned report (matches the prompt contract).
	private const REPORT_ALLOWED_TAGS = array(
		'p'      => array(),
		'strong' => array(),
		'em'     => array(),
		'br'     => array(),
		'a'      => array('href' => array()),
	);

	// Cap per race so a huge field can't blow up token usage / cost.
	private const MAX_RESULTS_PER_RACE = 200;

	// Stripped before sending to OpenAI. Raw seconds are replaced by the computed
	// `time` / `pbImprovement` fields; ids are internal and never needed in the text.
	private const REPORT_OMIT_FIELDS = array(
		'runnerId',
		'raceId',
		'performance',
		'previousPersonalBestPerformance',
		'previousPersonalBestResult',
	);

	public function getMeetings(int $eventId)
	{
		return $this->dataAccess->getMeetings($eventId);
	}

	public function getMeetingForRace(int $raceId)
	{
		$race = $this->racesCommand->getRace($raceId);

		if (is_wp_error($race)) {
			return new \WP_Error('rest_invalid_param', 'No race found for given Id', array('status' => 400));
		}

		$event = $this->dataAccess->getEvent($race->eventId);
		$teams = array();
		$results = array();

		if ($race->meetingId > 0) {
			$meeting = $this->dataAccess->getMeetingById($race->meetingId);
			$races = $this->dataAccess->getMeetingRaces($race->meetingId);
			$teams = $this->dataAccess->getMeetingTeams($race->meetingId);
			$results = $this->dataAccess->getMeetingResults($race->meetingId);
		} else {
			// Create a virtual meeting
			$meeting = new class($event->name, $race->date)
			{
				public $name;
				public $id = 0;
				public $fromDate;
				public $toDate;
				public $report = '';
				public $image = '';

				public function __construct($name, $date)
				{
					$this->name = $name;
					$this->fromDate = $date;
					$this->toDate = $date;
				}
			};
			
			$races = $this->dataAccess->getMeetingRacesForEventAndDate($race->eventId, $race->date);
		}

		if ($teams) {
			foreach ($teams as $team) {
				$team->results = array();
				if ($results) {
					foreach ($results as $result) {
						if ($team->teamId == $result->teamId) {
							$team->results[] = $result;
						}
					}
				}
			}
		}

		return new Meeting($meeting, $races, $teams, $event);
	}

	public function getMeeting(\WP_REST_Request $request)
	{

		$response = $this->dataAccess->getMeeting($request['meetingId']);

		return rest_ensure_response($response);
	}

	public function getMeetingById(\WP_REST_Request $request)
	{
		$meeting = $this->dataAccess->getMeetingById($request['meetingId']);
		$races = $this->dataAccess->getMeetingRaces($request['meetingId']);
		$teams = $this->dataAccess->getMeetingTeams($request['meetingId']);
		$results = $this->dataAccess->getMeetingResults($request['meetingId']);

		if ($teams) {
			foreach ($teams as $team) {
				$team->results = array();
				if ($results) {
					foreach ($results as $result) {
						if ($team->teamId == $result->teamId) {
							$team->results[] = $result;
						}
					}
				}
			}
		}

		$response = new Meeting($meeting, $races, $teams, null);

		return rest_ensure_response($response);
	}

	public function getMeetingRaces(\WP_REST_Request $request)
	{

		$response = $this->dataAccess->getMeetingRaces($request['meetingId']);

		return rest_ensure_response($response);
	}

	public function saveMeeting(\WP_REST_Request $request)
	{

		$response = $this->dataAccess->insertMeeting($request['meeting'], $request['eventId']);

		return rest_ensure_response($response);
	}

	public function generateMeetingReport(int $meetingId)
	{
		$meeting = $this->dataAccess->getMeetingById($meetingId);

		if (is_wp_error($meeting)) {
			return $meeting;
		}

		if (empty($meeting) || !isset($meeting->id) || $meeting->id <= 0) {
			return new \WP_Error('rest_invalid_param', 'No meeting found for given Id', array('status' => 404));
		}

		$meetingRaces = $this->dataAccess->getMeetingRaces($meetingId);

		if (is_wp_error($meetingRaces)) {
			return $meetingRaces;
		}

		$meetingRaces = is_array($meetingRaces) ? $meetingRaces : array();

		$instruction = OpenAIClient::loadInstruction(IPSWICH_JAFFA_API_PLUGIN_PATH . 'V2/Meetings/meeting-report-instruction.txt');
		if (is_wp_error($instruction)) {
			return $instruction;
		}

		$recordsByDistance = $this->getRecordsByDistance($meetingRaces);

		$athleteIds = array();
		$raceData   = array();

		foreach ($meetingRaces as $race) {
			$raceId          = isset($race->id) ? (int) $race->id : 0;
			$distanceRecords = $recordsByDistance[(int) ($race->distanceId ?? 0)] ?? array();

			$results = $raceId > 0 ? $this->resultsCommand->getRaceResults($raceId) : array();

			// A failed lookup must not silently become "no results" in a published report.
			if (is_wp_error($results)) {
				return $results;
			}

			$results = is_array($results) ? $results : array();

			foreach ($results as $result) {
				if (!empty($result->runnerId)) {
					$athleteIds[$result->runnerId] = true;
				}
			}

			$raceEntry = clone $race;
			unset($raceEntry->id, $raceEntry->distanceId);
			$raceEntry->totalResults = count($results);
			$raceEntry->results      = $this->prepareResultsForReport(
				array_slice($results, 0, self::MAX_RESULTS_PER_RACE),
				$distanceRecords
			);

			$raceData[] = $raceEntry;
		}

		$meetingForReport = clone $meeting;
		unset($meetingForReport->id, $meetingForReport->report, $meetingForReport->image);

		$json = wp_json_encode(array(
			'meeting' => $meetingForReport,
			'summary' => array(
				'raceCount'         => count($raceData),
				'jaffaAthleteCount' => count($athleteIds),
			),
			'races'   => $raceData,
		));

		if ($json === false) {
			return new \WP_Error('open_ai_api_error', 'Unable to encode the report data.', array('status' => 500));
		}

		$content = $this->openAI->complete($instruction, $json, array('temperature' => 0.2));
		if (is_wp_error($content)) {
			return $content;
		}

		return array(
			'success' => true,
			'content' => OpenAIClient::sanitiseHtml($content, self::REPORT_ALLOWED_TAGS),
		);
	}

	public function saveMeetingReport(\WP_REST_Request $request)
	{
		$meetingId = (int) $request['meetingId'];

		$meeting = $this->dataAccess->getMeetingById($meetingId);
		if (is_wp_error($meeting)) {
			return $meeting;
		}

		if (empty($meeting) || !isset($meeting->id) || $meeting->id <= 0) {
			return new \WP_Error('rest_invalid_param', 'No meeting found for given Id', array('status' => 404));
		}

		// Even authorised users can paste or generate unsafe markup: restrict what is stored.
		$report = OpenAIClient::sanitiseHtml((string) $request['report'], self::REPORT_ALLOWED_TAGS);
		if ($report === '') {
			return new \WP_Error('rest_invalid_param', 'Report is empty after sanitising.', array('status' => 400));
		}

		$imageUrl = !empty($request['featuredImage']) ? esc_url_raw(trim($request['featuredImage'])) : '';

		// NOTE: these are two separate updates, so they are not atomic. For that, add a
		// single MeetingsDataAccess::updateMeetingReport($id, $report, $imageUrl) that
		// does one UPDATE (I couldn't see MeetingsDataAccess to write it for you).
		$response = $this->dataAccess->updateMeeting($meetingId, 'report', $report);
		if (is_wp_error($response)) {
			return $response;
		}

		if ($imageUrl !== '') {
			$response = $this->dataAccess->updateMeeting($meetingId, 'featured_image_url', $imageUrl);
			if (is_wp_error($response)) {
				return $response;
			}
		}

		return rest_ensure_response($this->dataAccess->getMeetingById($meetingId));
	}

	/**
	 * Flat list of overall + age-category club records, keyed by distance id.
	 * Used only for server-side matching; it is no longer sent to the model.
	 */
	private function getRecordsByDistance(array $meetingRaces): array
	{
		$recordsByDistance = array();

		foreach ($meetingRaces as $race) {
			$distanceId = (int) ($race->distanceId ?? 0);

			if ($distanceId <= 0 || isset($recordsByDistance[$distanceId])) {
				continue;
			}

			$overall     = $this->recordsCommand->getOverallClubRecords((string) $distanceId);
			$ageCategory = $this->recordsCommand->getClubRecords($distanceId);

			$recordsByDistance[$distanceId] = array_merge(
				is_wp_error($overall) ? array() : (array) $overall,
				is_wp_error($ageCategory) ? array() : (array) $ageCategory
			);
		}

		return $recordsByDistance;
	}

	/**
	 * Does the arithmetic the model is bad at: readable times, PB improvement,
	 * club-record matching. The model only gets finished values to describe.
	 */
	private function prepareResultsForReport(array $results, array $distanceRecords): array
	{
		$prepared = array();

		foreach ($results as $result) {
			$row          = clone $result;
			$performance  = isset($row->performance) ? (float) $row->performance : 0.0;
			$previousBest = isset($row->previousPersonalBestPerformance) ? (float) $row->previousPersonalBestPerformance : 0.0;

			$row->time         = $performance > 0 ? $this->formatSeconds($performance) : null;
			$row->isClubRecord = $this->isClubRecord($row, $performance, $distanceRecords);

			// Improvement = previous best minus new time (a faster run is a smaller number).
			if (!empty($row->isPersonalBest) && $performance > 0 && $previousBest > $performance) {
				$row->pbImprovement = $this->formatDuration($previousBest - $performance);
			}

			foreach (self::REPORT_OMIT_FIELDS as $field) {
				unset($row->$field);
			}

			$prepared[] = $row;
		}

		return $prepared;
	}

	/** A result is a club record if the same runner holds a record with the same time. */
	private function isClubRecord($result, float $performance, array $distanceRecords): bool
	{
		$runnerId = $result->runnerId ?? null;

		if (empty($runnerId) || $performance <= 0) {
			return false;
		}

		foreach ($distanceRecords as $record) {
			$record = (object) $record;

			if (($record->runnerId ?? null) != $runnerId) {
				continue;
			}

			if (isset($record->raceId, $result->raceId) && $record->raceId != $result->raceId) {
				continue;
			}

			if (isset($record->performance) && abs((float) $record->performance - $performance) < 0.05) {
				return true;
			}
		}

		return false;
	}

	/** 184.5 => 3:04.5, 65.2 => 1:05.2, 3725 => 1:02:05 */
	private function formatSeconds(float $seconds): string
	{
		$tenths   = (int) round($seconds * 10);
		$hours    = intdiv($tenths, 36000);
		$minutes  = intdiv($tenths % 36000, 600);
		$secs     = intdiv($tenths % 600, 10);
		$fraction = $tenths % 10;

		$secText = str_pad((string) $secs, 2, '0', STR_PAD_LEFT) . ($fraction > 0 ? '.' . $fraction : '');

		return $hours > 0
			? sprintf('%d:%02d:%s', $hours, $minutes, $secText)
			: sprintf('%d:%s', $minutes, $secText);
	}

	/** 12 => "12 seconds", 62.5 => "1 minute 2.5 seconds" */
	private function formatDuration(float $seconds): string
	{
		$seconds   = round($seconds, 1);
		$minutes   = (int) floor($seconds / 60);
		$remainder = round($seconds - $minutes * 60, 1);
		$secText   = rtrim(rtrim(number_format($remainder, 1, '.', ''), '0'), '.');

		$parts = array();
		if ($minutes > 0) {
			$parts[] = $minutes . ($minutes === 1 ? ' minute' : ' minutes');
		}
		if ($remainder > 0 || empty($parts)) {
			$parts[] = $secText . ($secText === '1' ? ' second' : ' seconds');
		}

		return implode(' ', $parts);
	}

	public function updateMeeting(\WP_REST_Request $request)
	{
		$response = $this->dataAccess->updateMeeting($request['meetingId'], $request['field'], $request['value']);

		return rest_ensure_response($response);
	}

	public function deleteMeeting(\WP_REST_Request $request)
	{
		$response = $this->dataAccess->deleteMeeting($request['meetingId']);

		return rest_ensure_response($response);
	}
}
