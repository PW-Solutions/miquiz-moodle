<?php

require '../../config.php';
require_once "lib.php";

$show_overview = !isset($_GET['id']);

if (!$show_overview) {
    $id = intval($_GET['id']); // Course ID

    // Ensure that the course specified is valid
    if (!$course = $DB->get_record('course', array('id'=> $id))) {
        throw new moodle_exception('invalidcourseid');
    }

    $url = new moodle_url('/mod/miquiz/index.php', array('id'=>$id));
    $PAGE->set_url($url);

    require_login($course);
    $cansee_overview = has_capability('mod/miquiz:overview', context_user::instance($USER->id));

    //check if user has permissions to administrate course
    $context = context_course::instance($id);
    $is_manager =  has_capability('moodle/course:manageactivities', $context);
    if (!$is_manager) {
        $red_url = new moodle_url('/course/view.php', array('id'=>$course->id));
        header("Location: ".$red_url);
        die();
    }

    // retrieve all quiz cm's from db
    $sql = "select cm.id, m.name, cm.instance from {modules} m inner join {course_modules} cm on (cm.module=m.id)
            where m.name = 'miquiz' and cm.deletioninprogress = 0 and cm.course = :courseid";
    $res = $DB->get_records_sql($sql, ['courseid' => $id]);
} else {
    $url = new moodle_url('/mod/miquiz/index.php');
    $PAGE->set_url($url);

    $PAGE->set_context(context_system::instance());

    require_login();
    $cansee_overview = has_capability('mod/miquiz:overview', context_user::instance($USER->id));

    //check if user has permissions to see course overviews
    if (!$cansee_overview) {
        $red_url = new moodle_url('/');
        header("Location: ".$red_url);
        die();
    }

    // retrieve all quiz cm's from db
    $sql = "select cm.id, m.name, cm.instance from {modules} m inner join {course_modules} cm on (cm.module=m.id)
            where m.name = 'miquiz' and cm.deletioninprogress = 0";
    $res = $DB->get_records_sql($sql);
}

// Build basic miquiz objects
$miquizzes = [];
foreach ($res as $a_cm_entry) {
    $a_cm = get_coursemodule_from_id('miquiz', $a_cm_entry->id, 0, false, IGNORE_MISSING);
    if (!$a_cm) {
        // Orphaned course module (miquiz instance no longer exists).
        continue;
    }
    $miquiz = $DB->get_record('miquiz', array('id'=> $a_cm->instance));
    $a_course = $DB->get_record('course', array('id'=> $a_cm->course));
    if (!$miquiz || !$a_course) {
        continue;
    }

    $now = time();
    $currentState = miquiz::getCurrentStateForQuiz($miquiz);
    $status = get_string('miquiz_status_' . $currentState, 'miquiz');

    $miquizzes[] = [
        'id' => $a_cm->id,
        'course_id' => $a_course->id,
        'course_name' => $a_course->shortname,
        'name' => $miquiz->name,
        'assesstimestart' => $miquiz->assesstimestart,
        'assesstimefinish' => $miquiz->assesstimefinish,
        'num_questions' => count($DB->get_records('miquiz_questions', array('quizid' => $miquiz->id))),
        'status' => $status,
        'miquizcategoryid' => $miquiz->miquizcategoryid,
    ];
}

// Add stats and number of reports from miquiz server
$categoryIds = implode(',',array_map(function ($miquiz) {
    return $miquiz['miquizcategoryid'];
}, $miquizzes));
$stats = miquiz::api_get('api/categories/stats?categories=' . $categoryIds);
$reports = miquiz::api_get('api/categories/reports?categories=' . $categoryIds);
foreach ($miquizzes as &$miquiz) {
    $categoryId = $miquiz['miquizcategoryid'];
    $numberOfReports = count($reports[$categoryId]);

    $miquizStats = $stats[$categoryId];
    $answeredQuestions_training_total = $miquizStats["answeredQuestions"]["training"]["total"];
    $answeredQuestions_training_correct = $miquizStats["answeredQuestions"]["training"]["correct"];
    $answeredQuestions_training_wrong = $answeredQuestions_training_total - $answeredQuestions_training_correct;
    $answeredQuestions_duel_total = $miquizStats["answeredQuestions"]["duel"]["total"];
    $answeredQuestions_duel_correct = $miquizStats["answeredQuestions"]["duel"]["correct"];
    $answeredQuestions_duel_wrong = $answeredQuestions_duel_total - $answeredQuestions_duel_correct;

    $answeredQuestions_total = number_format($answeredQuestions_training_total + $answeredQuestions_duel_total, 0);
    $answeredQuestions_correct = number_format($answeredQuestions_training_correct + $answeredQuestions_duel_correct, 0);
    $answeredQuestions_wrong = number_format($answeredQuestions_training_wrong + $answeredQuestions_duel_wrong, 0);

    // TODO: There could be more than one report for a question
    $miquiz['num_questions_with_reports'] = $numberOfReports;
    $miquiz['answeredQuestions_total'] = "$answeredQuestions_total ($answeredQuestions_training_total / $answeredQuestions_duel_total)";
    $miquiz['answeredQuestions_correct'] = "$answeredQuestions_correct ($answeredQuestions_training_correct / $answeredQuestions_duel_correct)";
    $miquiz['answeredQuestions_wrong'] = "$answeredQuestions_wrong ($answeredQuestions_training_wrong / $answeredQuestions_duel_wrong)";
}

if (isset($_GET['download_categories'])) {
    // perform export
    $data = $_GET['download_categories'];
    foreach (explode(",", $data) as $miquizcategoryid) {
        $found = false;
        foreach ($miquizzes as $row) {
            if ($row['miquizcategoryid'] == $miquizcategoryid) {
                $found = true;
            }
        }
        if (!$found) {
            die();
        }
    }
    header('Content-Type: text/csv');
    header('Content-disposition: filename="export_'.time() .'.csv"');
    echo miquiz::api_get("api/categories/download?categories=".$data, ['return_raw' => true]);
    die();
}

echo $OUTPUT->header();
if (!$show_overview) {
    echo $OUTPUT->heading(get_string('miquiz_index_title', 'miquiz')." (".$course->fullname.")");
} else {
    echo $OUTPUT->heading(get_string('miquiz_index_title_overview', 'miquiz'));
}

// The first column (select checkboxes) is rendered by the template itself
$quiz_table_headings = [['name' => get_string('miquiz_view_coursename', 'miquiz')],
                        ['name' => get_string('miquiz_view_name', 'miquiz')],
                        ['name' => get_string('miquiz_create_assesstimestart', 'miquiz')],
                        ['name' => get_string('miquiz_create_assesstimefinish', 'miquiz')],
                        ['name' => get_string('miquiz_view_numquestions', 'miquiz')],
                        ['name' => get_string('miquiz_index_reports', 'miquiz')],
                        ['name' => get_string('miquiz_index_table_status', 'miquiz')],
                        ['name' => get_string('miquiz_view_numquestions', 'miquiz')],
                        ['name' => get_string('miquiz_cockpit_correct', 'miquiz')],
                        ['name' => get_string('miquiz_cockpit_incorrect', 'miquiz')]];

$quiz_table_body = [];
foreach ($miquizzes as $row) {
    array_push(
        $quiz_table_body,
        array(
        "miquizcategoryid" => $row['miquizcategoryid'],
        "id" => $row['id'],
        "name" => $row['name'],
        "course_id" => $row['course_id'],
        "course_name" => $row['course_name'],
        "assesstimestart" => date("d.m.Y, H:i", $row['assesstimestart']),
        "assesstimefinish" => date("d.m.Y, H:i", $row['assesstimefinish']),
        "num_questions" => $row['num_questions'],
        "num_questions_with_reports" => $row['num_questions_with_reports'],
        "status" => $row['status'],
        "answeredQuestions_total" => $row['answeredQuestions_total'],
        "answeredQuestions_correct" => $row['answeredQuestions_correct'],
        "answeredQuestions_wrong" => $row['answeredQuestions_wrong']
        )
    );
}

// Checkboxes to filter the table by status; the template's JavaScript applies them
$status_filter_options = [];
foreach (['not_started', 'training', 'productive', 'finished'] as $state) {
    $status_filter_options[] = [
        'state' => $state,
        'label' => get_string('miquiz_status_' . $state, 'miquiz'),
    ];
}

echo $PAGE->get_renderer('mod_miquiz')->render_from_template(
    'miquiz/index',
    array(
    'overview_button' => ($cansee_overview && !$show_overview),
    'quiz_table_headings' => $quiz_table_headings,
    'quiz_table_body' => $quiz_table_body,
    'status_filter_options' => $status_filter_options,
    'i18n_miquiz_index_filter_status' => get_string('miquiz_index_filter_status', 'miquiz'),
    'i18n_miquiz_index_overview' => get_string('miquiz_index_overview', 'miquiz'),
    'i18n_miquiz_index_download' => get_string('miquiz_index_download', 'miquiz'),
    // Labels for the download button once quizzes are selected; the JavaScript inserts the count
    // and shows them via textContent, so entities (e.g. &uuml;) are decoded here
    'i18n_miquiz_index_download_one' => html_entity_decode(get_string('miquiz_index_download_one', 'miquiz'), ENT_QUOTES, 'UTF-8'),
    'i18n_miquiz_index_download_many' => html_entity_decode(get_string('miquiz_index_download_many', 'miquiz', '{count}'), ENT_QUOTES, 'UTF-8'),
    'i18n_miquiz_index_selectall' => get_string('miquiz_index_selectall', 'miquiz'),
    // Decode entities (e.g. &auml;), since the string is shown via alert(), not as HTML
    'i18n_miquiz_index_noquizselected' => html_entity_decode(get_string('miquiz_index_noquizselected', 'miquiz'), ENT_QUOTES, 'UTF-8'),
    'download_url' => $url->out(false))
);
echo $OUTPUT->footer();
