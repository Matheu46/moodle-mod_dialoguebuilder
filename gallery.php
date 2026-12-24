<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Gallery view of submitted dialogues.
 *
 * @package    mod_dialoguebuilder
 * @copyright  2026 Matheus Mathias
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');

$id = required_param('id', PARAM_INT);

$cm = get_coursemodule_from_id('dialoguebuilder', $id, 0, false, MUST_EXIST);
$course = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
$dialoguebuilder = $DB->get_record('dialoguebuilder', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, true, $cm);
$context = context_module::instance($cm->id);

$PAGE->set_url(new moodle_url('/mod/dialoguebuilder/gallery.php', ['id' => $cm->id]));
$PAGE->set_context($context);
$PAGE->set_title(get_string('viewgallery', 'mod_dialoguebuilder'));
$PAGE->set_heading(format_string($course->fullname));

// Gallery visibility checks.
$canview = false;
$isteacher = has_capability('mod/dialoguebuilder:grade', $context);
if (isset($dialoguebuilder->gallerymode) && $dialoguebuilder->gallerymode > 0) {
    if ($isteacher) {
        $canview = true;
    } else {
        $now = time();
        $submission = $DB->get_record('dialoguebuilder_subs', [
            'dialoguebuilderid' => $dialoguebuilder->id,
            'userid' => $USER->id,
        ]);
        $hassubmitted = ($submission && $submission->status === 'submitted');

        if ($dialoguebuilder->gallerymode == 1) {
            // Free.
            $canview = true;
        } else if ($dialoguebuilder->gallerymode == 2) {
            // Post before view.
            if ($hassubmitted) {
                $canview = true;
            }
        } else if ($dialoguebuilder->gallerymode == 3) {
            // After deadline.
            if ($dialoguebuilder->timeclose > 0 && $now > $dialoguebuilder->timeclose) {
                $canview = true;
            }
        }
    }
}

if (!$canview) {
    throw new \moodle_exception('nopermissions', 'error', new moodle_url('/mod/dialoguebuilder/view.php', ['id' => $cm->id]));
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('viewgallery', 'mod_dialoguebuilder'));

echo html_writer::start_tag('div', ['class' => 'd-flex justify-content-between mb-3']);
$backurl = new moodle_url('/mod/dialoguebuilder/view.php', ['id' => $cm->id]);
echo html_writer::link($backurl, get_string('back', 'core'), ['class' => 'btn btn-secondary']);
echo html_writer::end_tag('div');

// Fetch all submitted submissions.
$userfieldsapi = \core_user\fields::for_name();
$userfields = $userfieldsapi->get_sql('u', false, '', '', false)->selects;

$sql = "SELECT ds.*, $userfields
        FROM {dialoguebuilder_subs} ds
        JOIN {user} u ON u.id = ds.userid
        WHERE ds.dialoguebuilderid = :dbid AND ds.status = :status
        ORDER BY ds.timecreated DESC, ds.id DESC";

$submissions = $DB->get_records_sql($sql, ['dbid' => $dialoguebuilder->id, 'status' => 'submitted']);

if (empty($submissions)) {
    echo $OUTPUT->notification(get_string('nosubmissions', 'mod_dialoguebuilder'), 'info');
} else {
    $cards = [];
    $fs = get_file_storage();

    // Bulk preload data.
    $subids = array_keys($submissions);
    [$insql, $inparams] = $DB->get_in_or_equal($subids);

    // Preload characters.
    $allchars = $DB->get_records_select('dialoguebuilder_chars', "submissionid $insql", $inparams, 'submissionid ASC, id ASC');
    $charsbysub = [];
    foreach ($allchars as $char) {
        $charsbysub[$char->submissionid][] = $char;
    }

    // Preload first lines.
    $linesql = "SELECT *
                  FROM {dialoguebuilder_lines}
                 WHERE submissionid $insql
              ORDER BY submissionid ASC, sortorder ASC";
    $alllines = $DB->get_records_sql($linesql, $inparams);
    $firstlines = [];
    foreach ($alllines as $line) {
        if (!isset($firstlines[$line->submissionid])) {
            $firstlines[$line->submissionid] = $line;
        }
    }

    // Preload avatar files for this context.
    $allfiles = $fs->get_area_files($context->id, 'mod_dialoguebuilder', 'avatar', false, 'itemid ASC, id DESC', false);
    $filesbyitem = [];
    foreach ($allfiles as $f) {
        if (!isset($filesbyitem[$f->get_itemid()])) {
            $filesbyitem[$f->get_itemid()] = $f;
        }
    }

    foreach ($submissions as $sub) {
        $fullname = fullname($sub);

        // Find characters to get avatars and title (first line).
        $characters = isset($charsbysub[$sub->id]) ? $charsbysub[$sub->id] : [];
        $avatars = [];
        $preview = '';

        if (!empty($characters)) {
            $charcount = 0;
            foreach ($characters as $char) {
                if ($charcount >= 2) {
                    break;
                }

                $avatarurl = $OUTPUT->image_url('u/f2')->out(false);
                if (isset($filesbyitem[$char->id])) {
                    $file = $filesbyitem[$char->id];
                    $avatarurl = moodle_url::make_pluginfile_url(
                        $file->get_contextid(),
                        $file->get_component(),
                        $file->get_filearea(),
                        $file->get_itemid(),
                        $file->get_filepath(),
                        $file->get_filename()
                    )->out(false);
                }

                $avatars[] = [
                    'url' => $avatarurl,
                    'is_second' => ($charcount === 1),
                ];
                $charcount++;
            }

            // Get first line for preview.
            if (isset($firstlines[$sub->id])) {
                $preview = shorten_text(strip_tags($firstlines[$sub->id]->text_content), 60);
            }
        } else {
            // Fallback if no characters.
            $avatars[] = [
                'url' => $OUTPUT->image_url('u/f2')->out(false),
                'is_second' => false,
            ];
        }


        $viewurl = new moodle_url(
            '/mod/dialoguebuilder/view_submission.php',
            ['id' => $cm->id, 'subid' => $sub->id],
            'region-main'
        );

        $cards[] = [
            'authorname' => $fullname,
            'avatars' => $avatars,
            'preview' => $preview,
            'viewurl' => $viewurl->out(false),
        ];
    }

    echo $OUTPUT->render_from_template('mod_dialoguebuilder/gallery', ['cards' => $cards]);
}

echo $OUTPUT->footer();
