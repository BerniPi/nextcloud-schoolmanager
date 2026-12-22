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
		['name' => 'course#updateGradeTypes', 'url' => '/api/v1/courses/{id}/grade-types', 'verb' => 'PUT'],
		['name' => 'course#updateStudentVisibility', 'url' => '/api/v1/courses/{id}/student-visibility', 'verb' => 'PUT'],
		['name' => 'course#updateAiPrompt', 'url' => '/api/v1/courses/{id}/ai-prompt', 'verb' => 'PUT'],
		['name' => 'course#updateTeachers', 'url' => '/api/v1/courses/{id}/teachers', 'verb' => 'PUT'],
		['name' => 'course#talkParticipants', 'url' => '/api/v1/courses/{id}/talk-participants', 'verb' => 'GET'],
		['name' => 'course#updateTalkRoom', 'url' => '/api/v1/courses/{id}/talk-room', 'verb' => 'PUT'],
		['name' => 'course#studentContacts', 'url' => '/api/v1/courses/{id}/student-contacts', 'verb' => 'GET'],
		['name' => 'course#studentInfo', 'url' => '/api/v1/courses/{id}/student-info', 'verb' => 'GET'],
		['name' => 'course#emails', 'url' => '/api/v1/courses/{id}/emails', 'verb' => 'GET'],
		['name' => 'course#timetable', 'url' => '/api/v1/courses/{id}/timetable', 'verb' => 'GET'],
		['name' => 'untis#updateCourseLink', 'url' => '/api/v1/courses/{id}/untis-link', 'verb' => 'PUT'],
		['name' => 'untis#lessons', 'url' => '/api/v1/teacher/untis-lessons', 'verb' => 'GET'],
		['name' => 'untis#teacherCodes', 'url' => '/api/v1/settings/teacher-codes', 'verb' => 'GET'],
		['name' => 'untis#updateTeacherCodes', 'url' => '/api/v1/settings/teacher-codes', 'verb' => 'PUT'],
		['name' => 'course#teachers', 'url' => '/api/v1/teachers', 'verb' => 'GET'],
		['name' => 'course#destroy', 'url' => '/api/v1/courses/{id}', 'verb' => 'DELETE'],
		['name' => 'course#materials', 'url' => '/api/v1/courses/{id}/materials', 'verb' => 'GET'],
		['name' => 'course#downloadMaterial', 'url' => '/api/v1/courses/{id}/materials/file', 'verb' => 'GET'],
		['name' => 'course#groups', 'url' => '/api/v1/groups', 'verb' => 'GET'],

		// Imported students (CSV + M365 auto-link)
		['name' => 'student#index', 'url' => '/api/v1/students', 'verb' => 'GET'],
		['name' => 'student#import', 'url' => '/api/v1/students/import', 'verb' => 'POST'],
		['name' => 'student#destroy', 'url' => '/api/v1/students/{id}', 'verb' => 'DELETE'],
		['name' => 'student#exportData', 'url' => '/api/v1/students/{id}/export', 'verb' => 'GET'],
		['name' => 'student#purge', 'url' => '/api/v1/students/{id}/purge', 'verb' => 'DELETE'],
		['name' => 'student#schoolYears', 'url' => '/api/v1/admin/school-years', 'verb' => 'GET'],
		['name' => 'student#purgeSchoolYear', 'url' => '/api/v1/admin/school-years/purge', 'verb' => 'POST'],

		// HÜ rounds & submissions (session auth)
		['name' => 'hue_round#index', 'url' => '/api/v1/rounds', 'verb' => 'GET'],
		['name' => 'hue_round#matrix', 'url' => '/api/v1/courses/{id}/rounds/matrix', 'verb' => 'GET'],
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

		// Mitarbeit (weekly + / ~ / − per ISO week)
		['name' => 'participation#index', 'url' => '/api/v1/courses/{id}/participation', 'verb' => 'GET'],
		['name' => 'participation#matrix', 'url' => '/api/v1/courses/{id}/participation/matrix', 'verb' => 'GET'],
		['name' => 'participation#set', 'url' => '/api/v1/courses/{id}/participation', 'verb' => 'POST'],

		// Tests & Schularbeiten
		['name' => 'assessment#index', 'url' => '/api/v1/courses/{id}/assessments', 'verb' => 'GET'],
		['name' => 'assessment#create', 'url' => '/api/v1/courses/{id}/assessments', 'verb' => 'POST'],
		['name' => 'assessment#roster', 'url' => '/api/v1/assessments/{id}', 'verb' => 'GET'],
		['name' => 'assessment#update', 'url' => '/api/v1/assessments/{id}/update', 'verb' => 'POST'],
		['name' => 'assessment#destroy', 'url' => '/api/v1/assessments/{id}', 'verb' => 'DELETE'],
		['name' => 'assessment#grade', 'url' => '/api/v1/assessments/{id}/grade', 'verb' => 'POST'],
		// Dateien zu Arbeiten (Angabe A/B, Lösung …) – nur für Lehrkräfte
		['name' => 'assessment#uploadFiles', 'url' => '/api/v1/assessments/{id}/files', 'verb' => 'POST'],
		['name' => 'assessment#downloadFile', 'url' => '/api/v1/assessment-files/{fileId}/file', 'verb' => 'GET'],
		['name' => 'assessment#deleteFile', 'url' => '/api/v1/assessment-files/{fileId}', 'verb' => 'DELETE'],
		['name' => 'assessment#returnPaper', 'url' => '/api/v1/assessments/{id}/return', 'verb' => 'POST'],
		['name' => 'assessment#returnAll', 'url' => '/api/v1/assessments/{id}/return-all', 'verb' => 'POST'],
		['name' => 'assessment#signReturn', 'url' => '/api/v1/assessments/{id}/sign-return', 'verb' => 'POST'],
		['name' => 'assessment#audit', 'url' => '/api/v1/assessments/{id}/audit', 'verb' => 'GET'],

		// Eigene Notenschlüssel-Vorlagen (Prozent- oder Punktegrenzen)
		['name' => 'grading_scale#save', 'url' => '/api/v1/grading-scales', 'verb' => 'POST'],
		['name' => 'grading_scale#destroy', 'url' => '/api/v1/grading-scales/{id}', 'verb' => 'DELETE'],

		// Eigene Notenarten-Vorlagen (freies Label + Default-Gewichtung, je Lehrkraft)
		['name' => 'custom_grade_type#index', 'url' => '/api/v1/custom-grade-types', 'verb' => 'GET'],
		['name' => 'custom_grade_type#save', 'url' => '/api/v1/custom-grade-types', 'verb' => 'POST'],
		['name' => 'custom_grade_type#destroy', 'url' => '/api/v1/custom-grade-types/{id}', 'verb' => 'DELETE'],

		// Überprüfungen (point-based observations)
		['name' => 'observation#index', 'url' => '/api/v1/courses/{id}/observations', 'verb' => 'GET'],
		['name' => 'observation#create', 'url' => '/api/v1/courses/{id}/observations', 'verb' => 'POST'],
		['name' => 'observation#update', 'url' => '/api/v1/observations/{id}/update', 'verb' => 'POST'],
		['name' => 'observation#destroy', 'url' => '/api/v1/observations/{id}', 'verb' => 'DELETE'],
		['name' => 'observation#score', 'url' => '/api/v1/observations/{id}/score', 'verb' => 'POST'],

		// Noten & Frühwarnung
		['name' => 'grade#evaluation', 'url' => '/api/v1/courses/{id}/grade-evaluation', 'verb' => 'GET'],
		['name' => 'grade#updateWeights', 'url' => '/api/v1/courses/{id}/weights', 'verb' => 'PUT'],
		['name' => 'grade#saveFinalGrade', 'url' => '/api/v1/courses/{id}/final-grades', 'verb' => 'POST'],
		['name' => 'grade#issueEarlyWarning', 'url' => '/api/v1/courses/{id}/early-warnings', 'verb' => 'POST'],
		['name' => 'grade#signEarlyWarning', 'url' => '/api/v1/early-warnings/{id}/sign', 'verb' => 'POST'],
		['name' => 'grade#resolveEarlyWarning', 'url' => '/api/v1/early-warnings/{id}/resolve', 'verb' => 'POST'],
		['name' => 'grade#deleteEarlyWarning', 'url' => '/api/v1/early-warnings/{id}', 'verb' => 'DELETE'],
		['name' => 'grade#export', 'url' => '/api/v1/courses/{id}/grade-export', 'verb' => 'GET'],
		['name' => 'grade#audit', 'url' => '/api/v1/courses/{id}/grade-audit', 'verb' => 'GET'],

		// Excel-Gesamtexport (.xlsx) & Text-/Datei-Import
		['name' => 'import_export#exportWorkbook', 'url' => '/api/v1/courses/{id}/export-xlsx', 'verb' => 'GET'],
		['name' => 'import_export#previewImport', 'url' => '/api/v1/courses/{id}/import/preview', 'verb' => 'POST'],
		['name' => 'import_export#executeImport', 'url' => '/api/v1/courses/{id}/import/execute', 'verb' => 'POST'],

		// Zwischennoten / Schulnachricht (Snapshots mit Stichtag)
		['name' => 'grade#snapshots', 'url' => '/api/v1/courses/{id}/snapshots', 'verb' => 'GET'],
		['name' => 'grade#createSnapshot', 'url' => '/api/v1/courses/{id}/snapshots', 'verb' => 'POST'],
		['name' => 'grade#updateSnapshot', 'url' => '/api/v1/snapshots/{id}', 'verb' => 'PUT'],
		['name' => 'grade#deleteSnapshot', 'url' => '/api/v1/snapshots/{id}', 'verb' => 'DELETE'],
		['name' => 'grade#saveSnapshotEntry', 'url' => '/api/v1/snapshots/{id}/entry', 'verb' => 'PUT'],
		['name' => 'grade#recalculateSnapshot', 'url' => '/api/v1/snapshots/{id}/recalculate', 'verb' => 'POST'],
		['name' => 'grade#exportSnapshot', 'url' => '/api/v1/snapshots/{id}/export', 'verb' => 'GET'],

		// Schüler: eigene Noten
		['name' => 'my_grades#meineNoten', 'url' => '/api/v1/meine-noten', 'verb' => 'GET'],

		// Admin settings
		['name' => 'settings#get', 'url' => '/api/v1/settings', 'verb' => 'GET'],
		['name' => 'settings#update', 'url' => '/api/v1/settings', 'verb' => 'POST'],
		['name' => 'settings#testAi', 'url' => '/api/v1/settings/test-ai', 'verb' => 'POST'],
		['name' => 'settings#testBgbbAdmin', 'url' => '/api/v1/settings/test-bgbb-admin', 'verb' => 'POST'],
		['name' => 'settings#getTeacherAiPrompt', 'url' => '/api/v1/teacher/ai-prompt', 'verb' => 'GET'],
		['name' => 'settings#updateTeacherAiPrompt', 'url' => '/api/v1/teacher/ai-prompt', 'verb' => 'POST'],
		['name' => 'settings#getTeacherWebUntisIcs', 'url' => '/api/v1/teacher/webuntis-ics', 'verb' => 'GET'],
		['name' => 'settings#updateTeacherWebUntisIcs', 'url' => '/api/v1/teacher/webuntis-ics', 'verb' => 'POST'],

		// HÜ-KI-API (stateless x-hue-api-key auth, compatible with Notenmanager)
		['name' => 'hue_api#rounds', 'url' => '/api/hue/rounds', 'verb' => 'GET'],
		['name' => 'hue_api#roundDetails', 'url' => '/api/hue/rounds/{id}', 'verb' => 'GET'],
		['name' => 'hue_api#angabe', 'url' => '/api/hue/rounds/{id}/angabe', 'verb' => 'GET'],
		['name' => 'hue_api#submissionFile', 'url' => '/api/hue/submissions/{id}/file', 'verb' => 'GET'],
		['name' => 'hue_api#submissionFileById', 'url' => '/api/hue/submission-files/{fileId}/file', 'verb' => 'GET'],
		['name' => 'hue_api#gradeSubmission', 'url' => '/api/hue/submissions/{id}/grade', 'verb' => 'POST'],
	],
];
