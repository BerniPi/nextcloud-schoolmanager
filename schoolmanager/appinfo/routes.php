<?php

declare(strict_types=1);

return [
	'routes' => [
		// Main app page
		['name' => 'page#index', 'url' => '/', 'verb' => 'GET'],

		// Courses & Nextcloud groups
		['name' => 'course#index', 'url' => '/api/v1/courses', 'verb' => 'GET'],
		['name' => 'course#create', 'url' => '/api/v1/courses', 'verb' => 'POST'],
		['name' => 'course#updateStudents', 'url' => '/api/v1/courses/{id}/students', 'verb' => 'PUT'],
		['name' => 'course#updateAiPrompt', 'url' => '/api/v1/courses/{id}/ai-prompt', 'verb' => 'PUT'],
		['name' => 'course#destroy', 'url' => '/api/v1/courses/{id}', 'verb' => 'DELETE'],
		['name' => 'course#materials', 'url' => '/api/v1/courses/{id}/materials', 'verb' => 'GET'],
		['name' => 'course#downloadMaterial', 'url' => '/api/v1/courses/{id}/materials/file', 'verb' => 'GET'],
		['name' => 'course#groups', 'url' => '/api/v1/groups', 'verb' => 'GET'],

		// Imported students (CSV + M365 auto-link)
		['name' => 'student#index', 'url' => '/api/v1/students', 'verb' => 'GET'],
		['name' => 'student#import', 'url' => '/api/v1/students/import', 'verb' => 'POST'],
		['name' => 'student#destroy', 'url' => '/api/v1/students/{id}', 'verb' => 'DELETE'],

		// HÜ rounds & submissions (session auth)
		['name' => 'hue_round#index', 'url' => '/api/v1/rounds', 'verb' => 'GET'],
		['name' => 'hue_round#create', 'url' => '/api/v1/rounds', 'verb' => 'POST'],
		['name' => 'hue_round#show', 'url' => '/api/v1/rounds/{id}', 'verb' => 'GET'],
		['name' => 'hue_round#update', 'url' => '/api/v1/rounds/{id}/update', 'verb' => 'POST'],
		['name' => 'hue_round#destroy', 'url' => '/api/v1/rounds/{id}', 'verb' => 'DELETE'],
		['name' => 'hue_round#downloadAngabe', 'url' => '/api/v1/rounds/{id}/angabe', 'verb' => 'GET'],
		['name' => 'hue_round#downloadSolution', 'url' => '/api/v1/rounds/{id}/solution', 'verb' => 'GET'],
		['name' => 'hue_round#upload', 'url' => '/api/v1/rounds/{id}/upload', 'verb' => 'POST'],
		['name' => 'hue_round#gradeStudent', 'url' => '/api/v1/rounds/{id}/grade-student', 'verb' => 'POST'],
		['name' => 'hue_round#downloadSubmission', 'url' => '/api/v1/submissions/{id}/file', 'verb' => 'GET'],
		['name' => 'hue_round#downloadSubmissionFile', 'url' => '/api/v1/submission-files/{fileId}/file', 'verb' => 'GET'],
		['name' => 'hue_round#deleteSubmissionFile', 'url' => '/api/v1/submission-files/{fileId}', 'verb' => 'DELETE'],
		['name' => 'hue_round#grade', 'url' => '/api/v1/submissions/{id}/grade', 'verb' => 'POST'],
		['name' => 'hue_round#aiReviewSubmission', 'url' => '/api/v1/submissions/{id}/ai-review', 'verb' => 'POST'],
		['name' => 'hue_round#returnSubmission', 'url' => '/api/v1/submissions/{id}/return', 'verb' => 'POST'],
		['name' => 'hue_round#returnAll', 'url' => '/api/v1/rounds/{id}/return-all', 'verb' => 'POST'],

		// Admin settings
		['name' => 'settings#get', 'url' => '/api/v1/settings', 'verb' => 'GET'],
		['name' => 'settings#update', 'url' => '/api/v1/settings', 'verb' => 'POST'],
		['name' => 'settings#testAi', 'url' => '/api/v1/settings/test-ai', 'verb' => 'POST'],
		['name' => 'settings#getTeacherAiPrompt', 'url' => '/api/v1/teacher/ai-prompt', 'verb' => 'GET'],
		['name' => 'settings#updateTeacherAiPrompt', 'url' => '/api/v1/teacher/ai-prompt', 'verb' => 'POST'],

		// HÜ-KI-API (stateless x-hue-api-key auth, compatible with Notenmanager)
		['name' => 'hue_api#rounds', 'url' => '/api/hue/rounds', 'verb' => 'GET'],
		['name' => 'hue_api#roundDetails', 'url' => '/api/hue/rounds/{id}', 'verb' => 'GET'],
		['name' => 'hue_api#angabe', 'url' => '/api/hue/rounds/{id}/angabe', 'verb' => 'GET'],
		['name' => 'hue_api#submissionFile', 'url' => '/api/hue/submissions/{id}/file', 'verb' => 'GET'],
		['name' => 'hue_api#submissionFileById', 'url' => '/api/hue/submission-files/{fileId}/file', 'verb' => 'GET'],
		['name' => 'hue_api#gradeSubmission', 'url' => '/api/hue/submissions/{id}/grade', 'verb' => 'POST'],
	],
];
