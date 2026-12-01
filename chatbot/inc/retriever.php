<?php
/**
 * GNCILink AI Assistant - retrieval layer (the "R" in RAG).
 *
 * Given a visitor question, decide what the question is about, run a few small
 * PREPARED queries against the existing CMS tables, and return a compact,
 * labelled text block for GroqCloud. Only public content is ever read:
 *   announcements/news/events  -> status = 'published'
 *   page_sections              -> status = 'published' on an 'active' page
 *   users / csrf_tokens / activity_logs / visitors tables are never touched.
 *
 * NOTE: getDB() uses native prepares, so no named placeholder is reused and
 * LIMITs are inlined as (int) casts.
 */
declare(strict_types=1);

require_once __DIR__ . '/knowledge.php';
require_once __DIR__ . '/../../includes/content-audience.php';
require_once __DIR__ . '/../../includes/event-categories.php';
require_once __DIR__ . '/../../includes/event-audience.php';
require_once __DIR__ . '/tuition.php';
require_once __DIR__ . '/../../includes/website-developers.php';
require_once __DIR__ . '/../../includes/normalized-content-lists.php';

final class GncbotRetriever
{
    private const MAX_CONTEXT_CHARS = 7000;

    private PDO $db;
    /** @var array<string,string> code => full name */
    private array $programNames;
    /** @var array<string,array> code => [dept_id, pdf_path] */
    private array $programRows = [];
    /** @var array<int,array> dept_id => department row */
    private array $departments = [];
    private array $pages;
    private array $inst;

    /** @var string[] */
    private array $blocks = [];
    private array $tuitionDocuments = [];
    /** @var array<string,array> url => [label,url] suggested link chips */
    private array $links = [];
    /** @var array<string,true> every URL that may legitimately appear in a reply */
    private array $allowed = [];
    public array $intents = [];
    public int $dbErrors = 0;
    public bool $offTopic = false;

    /** Words that make a question plausibly about the school even when no retriever matched. */
    private const SCHOOL_TERMS = '/\b(gnc|gncian\w*|guagua|school|college|campus|student\w*|teacher\w*|faculty|class\w*|semester|term|uniform|dress ?code|library|canteen|grades?|id|policy|policies|rules?|handbook|clearance|graduat\w+|diploma|transcript|enroll\w*|tuition|admission\w*|scholar\w*|program\w*|course\w*|dean|office|registrar|announce\w*|events?|news|vision|mission|alumni|principal|president|nstp|pampanga|home games|intramurals?|sports?|athletic\w*|varsity|badminton|basketball|volleyball|table tennis|sepak takraw|arnis|weightlifting|taekwondo|dance sports?|chess|athletes?|tryouts?)\b/u';
    public ?string $scopeProgram = null;
    private array $ctx;

    public function __construct(PDO $db, array $pageContext = [])
    {
        $this->db           = $db;
        $this->ctx          = $pageContext;
        $this->programNames = gncbot_program_names();
        $this->pages        = gncbot_page_urls();
        $this->inst         = gncbot_institution();
        $this->loadReferenceData();
        foreach ($this->pages as $p) {
            if (is_array($p)) { $this->allowed[$p['url']] = true; }
        }
    }

    // ---------------------------------------------------------------- public

    /**
     * @param string $message  current visitor message (already sanitised)
     * @param array  $history  prior turns: [['role'=>'user'|'model','text'=>...], ...]
     * @return array{context:string,links:array,allowed:array,intents:array,empty:bool}
     */
    public function retrieve(string $message, array $history = []): array
    {
        $q = $this->norm($message);

        // ---- resolve program scope: explicit > follow-up history > current page
        $explicit = $this->detectProgram($q);
        $program  = $explicit;
        $inferredFrom = null;
        if ($program === null && $this->looksLikeFollowUp($q)) {
            foreach (array_reverse($history) as $turn) {
                $p = $this->detectProgram($this->norm((string)($turn['text'] ?? '')));
                if ($p !== null) { $program = $p; $inferredFrom = 'earlier in this conversation'; break; }
            }
        }
        if ($program === null && !$this->wantsAllScope($q)) {
            $pc = (string)($this->ctx['program'] ?? '');
            if ($pc !== '' && isset($this->programNames[$pc])) {
                $program = $pc; $inferredFrom = 'the page the visitor is viewing';
            }
        }
        $this->scopeProgram = $program;

        // ---- department scope
        $dept = $this->detectDepartment($q);
        if ($dept === null && $program !== null) {
            $d = $this->programRows[$program]['dept_id'] ?? null;
            if ($d !== null && isset($this->departments[(int)$d])) { $dept = (int)$d; }
        }
        if ($dept === null && $explicit === null && !empty($this->ctx['dept'])) {
            foreach ($this->departments as $id => $d) {
                if (strcasecmp((string)$d['slug'], (string)$this->ctx['dept']) === 0) { $dept = (int)$id; }
            }
        }

        $i = $this->detectIntents($q, $program !== null);
        // A short answer to "which program/year?" should keep the tuition topic.
        if(!isset($i['tuition'])&&$this->looksLikeFollowUp($q)
            &&!preg_match('/\b(events?|announcements?|news|contact|offices?|where|vision|mission|requirements?|curriculum|subjects?|weather)\b/u',$q)) {
            foreach(array_reverse($history) as $turn) {
                if(($turn['role']??'')!=='user')continue;
                $previous=$this->detectIntents($this->norm((string)($turn['text']??'')),false);
                if(isset($previous['tuition'])){$i['tuition']=true;unset($i['events'],$i['announcements']);}
                break;
            }
        }
        $this->intents = $i;

        // Off-topic guard: nothing school-related at all and no conversation to follow up on.
        $this->offTopic = !$i && $program === null && $dept === null && !$history
            && !preg_match(self::SCHOOL_TERMS, $q);

        // "College of Computing" etc. that is not a GNCILink department: tell the model explicitly.
        $unknownCollege = null;
        if ($dept === null && preg_match('/\bcollege of ([a-z][a-z ,&]{2,50}?)(?= (?:offer|have|has|programs?|courses?|dean|department)\b|[?.!,]|$)/u', $q, $m)) {
            $unknownCollege = trim($m[1]);
        }

        // ---- header notes
        $notes = ['TODAY: ' . date('l, F j, Y, g:i A') . '.'];
        if ($program !== null) {
            $notes[] = 'SCOPE: program ' . gncbot_program_display_code($program) . ' (' . ($this->programNames[$program] ?? gncbot_program_display_code($program)) . ')'
                . ($inferredFrom ? ' - inferred from ' . $inferredFrom . ', not stated in the question.' : ' - stated by the visitor.');
        }
        if (!empty($this->ctx['title']) || !empty($this->ctx['url'])) {
            $notes[] = 'VISITOR IS CURRENTLY VIEWING: ' . ($this->ctx['title'] ?? '') . ' (' . ($this->ctx['url'] ?? '') . ').';
        }

        if ($unknownCollege !== null) {
            $notes[] = 'NOTE: The visitor mentioned "College of ' . $unknownCollege . '", which does NOT match any college department in GNCILink. Say you could not find it; do not assume it exists.';
        }

        // ---- run the retrievers in priority order
        if (isset($i['tuition']))          { $this->tuition($q, $program, $dept); }
        if (isset($i['admission']))        { $this->admissionRequirements($q, isset($i['basic_ed']), $program !== null); }
        if (isset($i['enrollment']))       { $this->enrollmentProcedures($q, isset($i['basic_ed'])); }
        if (isset($i['scholarships']))     { $this->scholarships($q); }
        if (isset($i['developers']))       { $this->developers(); }
        if ($program !== null)              { $this->programDetail($program); }
        if (isset($i['programs']) && $program === null) { $this->programList($dept); }
        if (isset($i['departments']))       { $this->departmentBlock($dept); }
        if (isset($i['announcements']))     { $this->announcements($program, $dept, $inferredFrom !== null && $explicit === null); }
        if (isset($i['events']))            { $this->events($program, $dept, $inferredFrom !== null && $explicit === null, $q); }
        if (isset($i['news']))              { $this->news(); }
        if (isset($i['vision_mission']))    { $this->pageSections(['vision-mission'], 'Vision and Mission'); }
        if (isset($i['about']))             { $this->pageSections(['about-us', 'history'], 'About GNC / History'); }
        if (isset($i['people']))            { $this->people($q); }
        if (isset($i['sports']))            { $this->sports(); }
        if (isset($i['offices']) || isset($i['contact']) || isset($i['gaps'])) { $this->offices($q, isset($i['contact']) && !isset($i['offices'])); }
        if (isset($i['location']))          { $this->location(); }
        if (isset($i['basic_ed']))          { $this->link('basic_education'); }
        if (isset($i['grad']))              { $this->link('graduate_school'); }
        if (isset($i['gaps']))              { $notes[] = 'NOTE: Only answer details actually retrieved here. Missing class schedules, curriculum/subject lists, exam dates, or unprinted fee amounts must not be invented.'; }

        // ---- nothing matched? cheap keyword search across public content
        if (!$this->blocks) { $this->keywordSearch($q); }

        $empty = !$this->blocks;
        $ctxText = implode("\n", $notes) . "\n\n" . ($empty
            ? "(No matching GNCILink information was found for this question.)\n"
            : $this->joinBlocks());

        return [
            'context' => $ctxText,
            'links'   => array_slice(array_values($this->links), 0, 3),
            'allowed' => array_keys($this->allowed),
            'intents' => array_keys($i),
            'empty'   => $empty,
            'offTopic' => $this->offTopic,
            'tuition_documents' => $this->tuitionDocuments,
        ];
    }

    private function tuition(string $q, ?string $program, ?int $dept): void
    {
        $category=null;
        if(preg_match('/\b(senior high|shs|grade (11|12))\b/u',$q))$category='senior-high-school';
        elseif(preg_match('/\b(graduate school|master\w*|doctor\w*|phd)\b/u',$q)||($dept!==null&&($this->departments[$dept]['slug']??'')==='graduate-school'))$category='graduate-school';
        elseif(preg_match('/\b(basic education|elementary|grade school|junior high|jhs|kindergarten|montessori|grade [1-9]|grade 10)\b/u',$q))$category='basic-education';
        elseif($program!==null||preg_match('/\bcollege\b/u',$q))$category='college';
        $url=gncbot_url('/pages/admission/tuition-fees.php');$this->allowed[$url]=true;$this->addLink('Tuition and Fees',$url);
        try{$this->tuitionDocuments=gncbot_tuition_documents($this->db,$q,$program,$this->programNames[$program??'']??'',$category);}
        catch(Throwable $e){$this->dbFail($e);$this->addBlock('Tuition and Fees','The published tuition schedules could not be loaded. Refer to the Tuition and Fees page: '.$url);return;}
        $lines=['Tuition and Fees page: '.$url.'. Read any attached published PDFs for exact amounts. Do not infer amounts from document titles.'];
        foreach($this->tuitionDocuments as $doc){$source=gncbot_url($doc['file_path']);$this->allowed[$source]=true;$this->addLink('Fee schedule: '.$this->clean($doc['title'],80),$source);$lines[]='- '.$this->clean($doc['title'],180).' ('.$doc['category_key'].') URL: '.$source;}
        if(!$this->tuitionDocuments)$lines[]='No matching published PDF is currently available. Ask which program/grade and school year the visitor needs, or refer to the tuition page and school office.';
        $lines[]='Documents are ranked by relevance, not guaranteed current. State the school year, semester, year level and payment basis printed in the schedule. If the question is general, clarify the program/grade and year. Do not use a different program or add line items to invent a total.';
        $this->addBlock('Published tuition and fee documents',implode("\n",$lines));
    }

    private function admissionRequirements(string $q, bool $isBasicEd, bool $hasCollegeProgram): void
    {
        $slugs = [];
        if ($isBasicEd && !preg_match('/\b(college|undergrad\w*|freshmen)\b/u', $q)) {
            $slugs = ['basic-education-admission-requirements'];
        } elseif ($hasCollegeProgram || preg_match('/\b(college|undergrad\w*|freshmen|transferee\w*)\b/u', $q)) {
            $slugs = ['college-admission-requirements'];
        } else {
            $slugs = ['college-admission-requirements', 'basic-education-admission-requirements'];
        }

        $lines = [];
        try {
            $in = implode(',', array_fill(0, count($slugs), '?'));
            $st = $this->db->prepare(
                "SELECT p.slug, s.section_key, s.title, s.content
                   FROM page_sections s
                   JOIN pages p ON p.page_id = s.page_id
                  WHERE p.status = 'active' AND s.status = 'published' AND p.slug IN ($in)
               ORDER BY p.display_order, s.display_order"
            );
            $st->execute($slugs);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $key = (string)$r['section_key'];
                if (str_starts_with($key, 'school_label_') || $key === 'hero_title') { continue; }
                $txt = $this->clean((string)$r['content'], 650);
                if ($txt === '') { continue; }
                $label = $r['title'] ? $this->clean((string)$r['title'], 80) : $key;
                $prefix = $r['slug'] === 'basic-education-admission-requirements' ? '[Basic Education] ' : '[College] ';
                $lines[] = '- ' . $prefix . $label . ': ' . $txt;
            }
        } catch (Throwable $e) {
            $this->dbFail($e);
        }

        if (in_array('college-admission-requirements', $slugs, true)) {
            $this->link('admission_college');
            $lines[] = 'College Admission Requirements page: ' . $this->pages['admission_college']['url'];
        }
        if (in_array('basic-education-admission-requirements', $slugs, true)) {
            $this->link('admission_basic');
            $lines[] = 'Basic Education Admission Requirements page: ' . $this->pages['admission_basic']['url'];
        }
        if ($lines) {
            $this->addBlock('Published Admission Requirements', implode("\n", $lines));
        }
    }

    private function enrollmentProcedures(string $q, bool $isBasicEd): void
    {
        $lines = [];
        // 1. Read published CMS sections for enrollment-procedures (basic education text & extra tabs/steps)
        try {
            $st = $this->db->prepare(
                "SELECT s.section_key, s.title, s.content
                   FROM page_sections s
                   JOIN pages p ON p.page_id = s.page_id
                  WHERE p.status = 'active' AND s.status = 'published' AND p.slug = 'enrollment-procedures'
               ORDER BY s.display_order"
            );
            $st->execute();
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $key = (string)$r['section_key'];
                if (str_starts_with($key, 'enrollment_tab_steps_')) {
                    $decoded = json_decode((string)$r['content'], true);
                    if (is_array($decoded) && $decoded) {
                        $stepSummaries = [];
                        foreach (array_slice($decoded, 0, 12) as $idx => $step) {
                            if (!is_array($step)) { continue; }
                            $t = $this->clean((string)($step['title'] ?? ''), 80);
                            $loc = $this->clean((string)($step['location'] ?? ''), 60);
                            $ins = $this->clean((string)($step['instruction'] ?? ''), 140);
                            if ($t !== '' || $ins !== '') {
                                $stepSummaries[] = 'Step ' . ($idx + 1) . ' (' . $t . ($loc !== '' ? ', ' . $loc : '') . '): ' . $ins;
                            }
                        }
                        if ($stepSummaries) {
                            $lines[] = ($this->clean((string)($r['title'] ?: $key), 80)) . ': ' . implode(' | ', $stepSummaries);
                        }
                    }
                    continue;
                }
                $txt = $this->clean((string)$r['content'], 500);
                if ($txt !== '') {
                    $lines[] = '- ' . $this->clean((string)($r['title'] ?: $key), 80) . ': ' . $txt;
                }
            }
        } catch (Throwable $e) {
            $this->dbFail($e);
        }

        // 2. Read published Basic Education ordered enrollment steps if the table exists
        try {
            $steps = $this->db->query(
                'SELECT title, location, instruction FROM basic_enrollment_steps ORDER BY display_order, step_id LIMIT 15'
            )->fetchAll(PDO::FETCH_ASSOC);
            if ($steps) {
                $stepLines = [];
                foreach ($steps as $idx => $s) {
                    $t = $this->clean((string)$s['title'], 80);
                    $loc = $this->clean((string)$s['location'], 60);
                    $ins = $this->clean((string)$s['instruction'], 140);
                    $stepLines[] = 'Step ' . ($idx + 1) . ' (' . $t . ($loc !== '' ? ', ' . $loc : '') . '): ' . $ins;
                }
                $lines[] = 'Basic Education Enrollment Steps: ' . implode(' | ', $stepLines);
            }
        } catch (PDOException $e) {
            if ($e->getCode() !== '42S02') { $this->dbFail($e); }
        } catch (Throwable $e) {
            $this->dbFail($e);
        }

        // 3. Include the published College Enrollment Procedures summary (from enrollment-procedures.php) when relevant
        if (!$isBasicEd || preg_match('/\b(college|freshmen|transferee\w*|old student)\b/u', $q)) {
            $lines[] = 'College Incoming Freshmen Enrollment Steps (10 steps): '
                . '1. Registrar\'s Office (Window 9): Secure enrollment procedure and Student Profile; '
                . '2. Business Office (Window 1 or 2): Pay Classification Test fee; '
                . '3. Guidance Office (GH 200): Take Classification Test; '
                . '4. Registrar\'s Office (Window 8 or 9): Submit required credentials; '
                . '5. Registrar\'s Office (Window 9): Claim official Enrollment Form; '
                . '6. Dean\'s Office: Pay Club Membership Fee; '
                . '7. MIS Office (LH 200): Have ID picture taken; '
                . '8. College Library (PH 200): Secure Library Card; '
                . '9. Business Office (Window 1 or 2): Complete fee assessment and receive Class Cards; '
                . '10. Registrar\'s Office (Window 7 or 8): Have Class Cards validated.';
            $lines[] = 'For Transferees and Old Students, see the full tabs on the Enrollment Procedures page.';
        }

        $lines[] = 'Enrollment Procedures page: ' . $this->pages['enrollment']['url'];
        $this->addBlock('Published Enrollment Procedures', implode("\n", $lines));
        $this->link('enrollment');
        $this->link($isBasicEd ? 'admission_basic' : 'admission_college');
    }

    private function scholarships(string $q): void
    {
        $lines = [];
        $stored = [];
        try {
            $st = $this->db->prepare("SELECT field_key, content FROM tuition_fee_content WHERE field_key LIKE 'scholarship_%'");
            $st->execute();
            $stored = $st->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
        } catch (PDOException $e) {
            if ($e->getCode() !== '42S02') { $this->dbFail($e); }
        } catch (Throwable $e) {
            $this->dbFail($e);
        }

        // Resolve scholarship categories (normalized table when migrated, else compatibility JSON/defaults)
        $categories = ['gnc' => 'GNC Scholarships', 'government' => 'Government Scholarships'];
        try {
            $mig = $this->db->prepare('SELECT 1 FROM content_migrations WHERE migration_key = ?');
            $mig->execute(['scholarship-categories-v1']);
            if ($mig->fetchColumn()) {
                $catRows = $this->db->query('SELECT category_id, category_name FROM scholarship_categories ORDER BY display_order, category_id')->fetchAll(PDO::FETCH_ASSOC);
                if ($catRows) {
                    $categories = [];
                    foreach ($catRows as $cr) { $categories[(string)$cr['category_id']] = $this->clean((string)$cr['category_name'], 80); }
                }
            } elseif (!empty($stored['scholarship_categories'])) {
                $decCats = json_decode((string)$stored['scholarship_categories'], true);
                if (is_array($decCats)) {
                    $categories = [];
                    foreach ($decCats as $cr) {
                        if (is_array($cr) && !empty($cr['id']) && !empty($cr['label'])) {
                            $categories[(string)$cr['id']] = $this->clean((string)$cr['label'], 80);
                        }
                    }
                }
            }
        } catch (PDOException $e) {
            if ($e->getCode() !== '42S02') { $this->dbFail($e); }
        } catch (Throwable $e) {
            $this->dbFail($e);
        }

        $lines[] = 'Scholarship categories: ' . implode(', ', array_values($categories)) . '.';

        // Published custom scholarship entries
        if (!empty($stored['scholarship_entries'])) {
            $entries = json_decode((string)$stored['scholarship_entries'], true);
            if (is_array($entries)) {
                foreach (array_slice($entries, 0, 12) as $entry) {
                    if (!is_array($entry) || empty($entry['title'])) { continue; }
                    $catLabel = $categories[(string)($entry['category'] ?? '')] ?? (string)($entry['category'] ?? 'Scholarship');
                    $parts = [$this->clean((string)$entry['title'], 120) . ' [' . $catLabel . ']'];
                    foreach (['description' => 'Details', 'eligibility' => 'Eligibility', 'benefits' => 'Benefits', 'application' => 'Application'] as $k => $lbl) {
                        if (!empty($entry[$k])) { $parts[] = $lbl . ': ' . $this->clean((string)$entry[$k], 220); }
                    }
                    if (!empty($entry['pdf']) && preg_match('#^/uploads/scholarships/[a-f0-9]{32}\.pdf$#D', (string)$entry['pdf'])) {
                        $pdfUrl = gncbot_url((string)$entry['pdf']);
                        $this->allowed[$pdfUrl] = true;
                        $parts[] = 'PDF: ' . $pdfUrl;
                    }
                    $lines[] = '- ' . implode(' | ', $parts);
                }
            }
        }

        // Standard GNC Academic & Athletic scholarship summary (reflecting any admin edits in scholarship_text_*)
        $txt = static fn(string $key, string $fallback) => isset($stored['scholarship_text_' . $key]) && trim((string)$stored['scholarship_text_' . $key]) !== ''
            ? trim(strip_tags((string)$stored['scholarship_text_' . $key]))
            : $fallback;
        $lines[] = 'GNC Academic Scholarships: '
            . 'College Incoming Freshmen — Rank 1 (' . $txt('collegeIncoming_0_pct', '100') . '% Full Scholarship), Rank 2 (' . $txt('collegeIncoming_1_pct', '50') . '% Half Scholarship); '
            . 'College Continuing Students — President\'s Lister (' . $txt('collegeOld_0_pct', '50') . '% Half Scholarship), Dean\'s Lister (' . $txt('collegeOld_1_pct', '25') . '% Partial Scholarship); '
            . 'Basic Education Incoming Grade 7 — Regular Rank 1 (' . $txt('incomingGrade7_0_pct', '100') . '%), Regular Rank 2 (' . $txt('incomingGrade7_1_pct', '50') . '%), Montessori Rank 1 (' . $txt('incomingGrade7_2_pct', '50') . '%), Montessori Rank 2 (' . $txt('incomingGrade7_3_pct', '25') . '%); '
            . 'Basic Education Continuing Montessori — 1st Honor (' . $txt('oldStudents_0_pct', '50') . '%), 2nd Honor (' . $txt('oldStudents_1_pct', '25') . '%).';
        $lines[] = 'Application requirements (College Academic Scholarship): '
            . $txt('requirement_0', 'To be a regular student.') . ' '
            . $txt('requirement_1', 'Letter of Application addressed to GNCI President signed by the Dean.') . ' '
            . $txt('requirement_2', 'Grades from Last Semester (all course subject grades 1.8 and above).') . ' '
            . $txt('requirement_3', 'Submit all requirements at Business Office Window 3.');
        $lines[] = 'Athletic Scholarship is also listed on the Scholarship Opportunities page.';
        $lines[] = 'Scholarship Opportunities page: ' . $this->pages['scholarships']['url'];

        $this->addBlock('Published Scholarship Opportunities', implode("\n", $lines));
        $this->link('scholarships');
    }

    // ------------------------------------------------------ reference loading

    private function loadReferenceData(): void
    {
        try {
            $st = $this->db->query(
                "SELECT p.program_code, p.program_name, p.dept_id, m.file_path AS pdf_path
                   FROM programs p LEFT JOIN media_library m ON m.media_id = p.pdf_media_id
                   LEFT JOIN departments d ON d.dept_id = p.dept_id
                  WHERE p.is_published = 1 AND (p.dept_id IS NULL OR d.archived_at IS NULL)
               ORDER BY p.program_code"
            );
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $this->programRows[$r['program_code']] = ['dept_id' => $r['dept_id'], 'pdf_path' => $r['pdf_path']];
                if (trim((string)($r['program_name'] ?? '')) !== '') $this->programNames[$r['program_code']] = trim($r['program_name']);
            }
            $st = $this->db->query(
                "SELECT dept_id, dept_name, slug, department_type, dean_name, dean_title, dean_phone, dean_email, dean_office, dean_hours
                   FROM departments WHERE archived_at IS NULL ORDER BY dept_id"
            );
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $this->departments[(int)$r['dept_id']] = $r; }
        } catch (Throwable $e) {
            $this->dbErrors++;
            error_log('[gncbot] reference load failed: ' . $e->getMessage());
        }
        // Only programs that really exist in the CMS are valid scopes.
        if ($this->programRows) {
            $this->programNames = array_intersect_key($this->programNames, $this->programRows)
                + array_fill_keys(array_diff(array_keys($this->programRows), array_keys($this->programNames)), '');
            foreach ($this->programNames as $c => $n) { if ($n === '' || $n === $c) { $this->programNames[$c] = gncbot_program_display_code($c); } }
        }
    }

    // ------------------------------------------------------------- detection

    private function norm(string $s): string
    {
        $s = mb_strtolower($s, 'UTF-8');
        $s = preg_replace('/[\x{2019}\x{2018}]/u', "'", $s) ?? $s;          // curly apostrophes
        $s = preg_replace("/'s\\b/u", '', $s) ?? $s;                       // possessives: registrar's -> registrar
        $s = preg_replace('/[^\p{L}\p{N}\-\' ]+/u', ' ', $s) ?? $s;
        return trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
    }

    private function looksLikeFollowUp(string $q): bool
    {
        return mb_strlen($q) < 60 && (bool)preg_match('/\b(it|its|that|this|those|them|there|more|also|again|same|what about|how about|and the|ito|nito|niyan)\b/u', $q)
            || str_word_count($q) <= 4;
    }

    private function wantsAllScope(string $q): bool
    {
        return (bool)preg_match('/\b(all programs|all (the )?(events|announcements)|school[- ]?wide|campus[- ]?wide|whole school|overall|in general|any program|other programs|every program)\b/u', $q);
    }

    private function detectProgram(string $q): ?string
    {
        if ($q === '' || !$this->programNames) { return null; }

        // Remove department names first so "College of Nursing" is not read as the BSN program.
        $stripped = $q;
        foreach ($this->departments as $d) {
            $stripped = str_ireplace(mb_strtolower((string)$d['dept_name']), ' ', $stripped);
        }

        $best = null; $bestPos = PHP_INT_MAX;
        $consider = function (string $code, int $pos) use (&$best, &$bestPos) {
            if ($pos < $bestPos) { $best = $code; $bestPos = $pos; }
        };

        foreach ($this->programNames as $code => $name) {
            $lc = mb_strtolower($code);
            if (preg_match('/(?<![a-z0-9])' . preg_quote($lc, '/') . '(?![a-z0-9])/u', $q, $m, PREG_OFFSET_CAPTURE)) {
                $consider($code, (int)$m[0][1]);
            }
            // alias: code without the major suffix ("bsba" for BSBA-FM) when unambiguous
            if (str_contains($lc, '-')) {
                $alias = explode('-', $lc)[0];
                $dupes = array_filter(array_keys($this->programNames), fn($c) => explode('-', mb_strtolower($c))[0] === $alias);
                if (count($dupes) === 1 && preg_match('/(?<![a-z0-9])' . preg_quote($alias, '/') . '(?![a-z0-9])/u', $q, $m, PREG_OFFSET_CAPTURE)) {
                    $consider($code, (int)$m[0][1]);
                }
            }
            // full-name tails ("information technology", "civil engineering", ...)
            $tail = mb_strtolower(preg_replace('/^bachelor of (science|arts) in /i', '', $name) ?? $name);
            $tail = trim(preg_replace('/ major in .*/', '', $tail) ?? $tail);
            if (mb_strlen($tail) >= 7) {
                $pos = mb_strpos($stripped, $tail);
                if ($pos !== false) { $consider($code, (int)$pos); }
            }
        }
        return $best;
    }

    private function detectDepartment(string $q): ?int
    {
        foreach ($this->departments as $id => $d) {
            $name = mb_strtolower((string)$d['dept_name']);
            $slug = mb_strtolower((string)$d['slug']);
            if (str_contains($q, $name)) { return (int)$id; }
            if ($slug !== '' && preg_match('/(?<![a-z0-9])' . preg_quote($slug, '/') . '(?![a-z0-9])/u', $q)) { return (int)$id; }
            // "college of nursing" style shorthand
            $short = preg_replace('/^college of /', '', $name);
            if ($short !== $name && mb_strlen($short) > 6 && preg_match('/\bcollege of ' . preg_quote($short, '/') . '\b/u', $q)) { return (int)$id; }
        }
        return null;
    }

    /** @return array<string,true> */
    private function detectIntents(string $q, bool $hasProgram): array
    {
        $rules = [
            'announcements'  => '/\b(announce\w*|advisor\w*|notice|suspen\w+|cancel\w*|bulletin|update\w*|memo|pinned)\b/u',
            'events'         => '/\b(events?|calendar|activit\w+|upcoming|happening|holidays?|celebrat\w+|intramurals?|foundation day)\b/u',
            'news'           => '/\b(news|articles?|press)\b/u',
            'programs'       => '/\b(programs?|courses?|degrees?|majors?|offer\w*|bachelor\w*|undergrad\w*)\b/u',
            'departments'    => '/\b(departments?|colleges?|deans?|faculty)\b/u',
            'vision_mission' => '/\b(vision|mission|core values?|philosophy|objectives?|goals?|mga layunin)\b/u',
            'about'          => '/\b(about gnc|about the school|history|founded|established|who is gnc|what is gnc|about us)\b/u',
            'contact'        => '/\b(contact|phone|telephone|number|e-?mail|call|reach)\b/u',
            'location'       => '/\b(where|located|location|address|directions?|map|navigat\w+|how to get|saan)\b/u',
            'offices'        => '/\b(offices?|registrar|librar\w+|clinic|guidance|business office|cashier|student affairs|osa|security|mis|nstp|printing|purchasing|technician|stockroom|student services?|hours|open|office hours)\b/u',
            'sports'         => '/\b(sports?|athletics?|varsity|teams?|tryouts?|badminton|basketball|volleyball|table tennis|sepak takraw|arnis|weightlifting|taekwondo|dance sports?|chess|athletes?)\b/u',
            'people'         => '/\b(president|chairman|chairwoman|trustees?|principal|administrators?|administration|board|officers?|who is|head of|directress|director|librarian|treasurer)\b/u',
            'basic_ed'       => '/\b(basic education|elementary|junior high|senior high|grade school|high school|kindergarten|shs|jhs|montessori|grade \d+)\b/u',
            'grad'           => '/\b(graduate school|master\w*|doctor\w*|phd|thesis)\b/u',
            'admission'      => '/\b(admission\w*|requirements?|transferee\w*|freshmen|apply|application|documents? needed)\b/u',
            'enrollment'     => '/\b(enroll\w*|enrol\w*|class cards?|classification test)\b/u',
            'scholarships'   => '/\b(scholarships?|scholars?|financial aid|grants?|discounts?|president\'?s lister|dean\'?s lister)\b/u',
            'gaps'           => '/\b(tuition|fees?|cost|how much|payments?|scholarships?|admission\w*|requirements?|enroll\w*|enrol\w*|apply|application|schedules?|curriculum|subjects?|deadline|entrance|exam\w*|price|magkano)\b/u',
            'tuition'        => '/\b(tuition|fees?|matrikula|magkano|how much|how match|school costs?)\b/u',
        ];
        $out = [];
        foreach ($rules as $k => $re) {
            if (preg_match($re, $q)) { $out[$k] = true; }
        }
        // Website credits are in scope; general coding/developer questions remain unrelated.
        $site = '(?:this (?:web)?site|the (?:web)?site|our (?:web)?site|gncilink|gnc ?link|gnc (?:web)?site)';
        if (preg_match('/\b(?:developers? corner|devs? corner|(?:website|site) (?:developers?|creators?|team)|(?:developers?|creators?|devs?) (?:of |behind |for )?(?:' . $site . ')|(?:who|sino)\b.*\b(?:built|created|developed|made|designed|gumawa|nag develop)\b.*\b' . $site . ')\b/u', $q)) {
            $out['developers'] = true;
        }
        // "where is the registrar" is an office question, not a campus-location one
        if (isset($out['offices']) && isset($out['location']) && !preg_match('/\b(gnc|school|college|campus)\b/u', $q)) { unset($out['location']); }
        if (isset($out['location']) && isset($out['offices'])) { /* keep both */ }
        // a program scope with no other topic -> program overview + its announcements/events
        if ($hasProgram && !array_intersect_key($out, array_flip(['announcements', 'events', 'news', 'gaps', 'contact', 'offices', 'people', 'developers']))) {
            $out['announcements'] = true; $out['events'] = true;
        }
        // "latest/recent" alone -> announcements
        if (!$out && preg_match('/\b(latest|recent|newest)\b/u', $q)) { $out['announcements'] = true; }
        // "programs" with a program scope is covered by programDetail
        if ($hasProgram) { unset($out['programs']); }
        // "sports program" is an athletic inquiry; do not pull academic college degree catalog
        if (isset($out['sports']) && !preg_match('/\b(academic|college|degree|bachelor|undergrad\w*|curriculum)\b/u', $q)) {
            unset($out['programs']);
        }
        // "sports" queries already get full sports office/coordinator info; do not pull unrelated office directories
        if (isset($out['sports']) && !preg_match('/\b(registrar|clinic|cashier|guidance|accounting|library|librar\w+|admission|finance|osa|student affairs)\b/u', $q)) {
            unset($out['offices']);
        }
        // When viewing the Athletics & Sports page, generic "programs" questions refer to sports programs
        if (preg_match('/athletics[-_ ]sports/i', (string)($this->ctx['url'] ?? '')) || stripos((string)($this->ctx['title'] ?? ''), 'athletics') !== false) {
            if (isset($out['programs']) && !$hasProgram) {
                $out['sports'] = true;
                unset($out['programs']);
            }
        }
        return $out;
    }

    // ------------------------------------------------------------- retrievers

    private function developers(): void
    {
        $lines = ['The GNCILink website capstone team, as credited in the Developers Corner:'];
        foreach (gncWebsiteDevelopers() as $member) {
            $lines[] = $member['name'] . ' - ' . $member['role'];
        }
        $lines[] = 'Page: ' . $this->pages['developers']['url'];
        $this->addBlock('GNCILink website developers', implode("\n", $lines));
        $this->link('developers');
    }

    private function programList(?int $dept): void
    {
        $by = [];
        foreach ($this->departments as $id => $department) {
            if ($dept !== null && $id !== $dept) continue;
            if ($dept === null && ($department['department_type'] ?? 'college') === 'basic-education') continue;
            $by[$id] = [];
        }
        foreach ($this->programRows as $code => $r) {
            $d = (int)($r['dept_id'] ?? 0);
            if ($dept !== null && $d !== $dept) { continue; }
            $by[$d][] = $code;
        }
        if (!$by) { return; }
        $lines = [];
        foreach ($by as $d => $codes) {
            $dn = $this->departments[$d]['dept_name'] ?? 'Unassigned';
            $lines[] = $dn . ':';
            foreach ($codes as $c) { $lines[] = '  - ' . gncbot_program_display_code($c) . ' - ' . $this->programNames[$c]; }
            if (!$codes) $lines[] = '  - This department is listed on GNCILink, but no published program details are listed yet. Do not infer a degree name.';
        }
        $this->addBlock('College programs offered (' . count($this->programRows) . ' programs in total on GNCILink' . ($dept !== null ? '; filtered to one department' : '') . ')', implode("\n", $lines));
        $this->link('college_departments');
    }

    private function programDetail(string $code): void
    {
        $r = $this->programRows[$code] ?? null;
        if (!$r) { return; }
        $displayCode = gncbot_program_display_code($code);
        $name = $this->programNames[$code] ?? $displayCode;
        $lines = ["Program code: $displayCode", "Full name: $name"];
        $d = $this->departments[(int)($r['dept_id'] ?? 0)] ?? null;
        if ($d) {
            $lines[] = 'Department: ' . $d['dept_name'];
            if (!empty($d['dean_name'])) { $lines[] = 'Dean: ' . $d['dean_name'] . (!empty($d['dean_title']) ? ' (' . $d['dean_title'] . ')' : ''); }
            $contact = array_filter([
                !empty($d['dean_phone']) ? 'phone ' . $d['dean_phone'] : null,
                !empty($d['dean_email']) ? 'email ' . $d['dean_email'] : null,
                !empty($d['dean_office']) ? 'office ' . $d['dean_office'] : null,
                !empty($d['dean_hours']) ? 'hours ' . $this->oneLine($d['dean_hours']) : null,
            ]);
            if ($contact) { $lines[] = 'Dean\'s office contact: ' . implode('; ', $contact); }
        }
        if (!empty($r['pdf_path']) && !str_contains((string)$r['pdf_path'], '..')) {
            $pdf = ($r['pdf_path'][0] === '/') ? gncbot_url((string)$r['pdf_path']) : (string)$r['pdf_path'];
            $lines[] = 'Program PDF available: ' . $pdf;
            $this->allowed[$pdf] = true;
            $this->addLink('Program PDF (' . $displayCode . ')', $pdf);
        }
        $lines[] = 'Program events page: ' . gncbot_program_events_url($code);
        $this->allowed[gncbot_program_events_url($code)] = true;
        $lines[] = '(This program catalog entry has no curriculum or admission details. Tuition amounts, when available, come from the separately retrieved published fee schedules.)';
        $this->addBlock("Program: $displayCode", implode("\n", $lines));
        $this->link('college_departments');
    }

    private function departmentBlock(?int $dept): void
    {
        $lines = [];
        foreach ($this->departments as $id => $d) {
            if ($dept !== null && (int)$id !== $dept) { continue; }
            $progs = [];
            foreach ($this->programRows as $c => $r) { if ((int)$r['dept_id'] === (int)$id) { $progs[] = gncbot_program_display_code($c); } }
            $line = '- ' . $d['dept_name'] . ($d['slug'] ? ' (' . strtoupper($d['slug']) . ')' : '')
                  . ($d['dean_name'] ? '; Dean: ' . $d['dean_name'] : '')
                  . ($progs ? '; programs: ' . implode(', ', $progs) : '');
            if ($dept !== null) {
                $c = array_filter([$d['dean_phone'] ?? '', $d['dean_email'] ?? '', $d['dean_office'] ?? '', $this->oneLine((string)($d['dean_hours'] ?? ''))]);
                if ($c) { $line .= '; contact: ' . implode(' | ', $c); }
            }
            $lines[] = $line;
        }
        if ($lines) { $this->addBlock('College departments', implode("\n", $lines)); $this->link('college_departments'); }
    }

    /** Read-only audience predicate; child lists take precedence over legacy mirrors. */
    private function audienceCondition(string $kind, string $alias, ?string $program, ?int $dept): array {
        if($program===null&&$dept===null)return ['',[]];
        $programDepartments=array_map(static fn($row)=>(int)$row['dept_id'],$this->programRows);
        if($program!==null)$dept=$programDepartments[$program]??null;
        $id=$kind.'_id';$deps=$kind.'_departments';$progs=$kind.'_programs';$args=[];
        $hasLists=true;try{$this->db->query("SELECT 1 FROM $deps LIMIT 0");$this->db->query("SELECT 1 FROM $progs LIMIT 0");}catch(PDOException $e){$hasLists=false;}
        $legacyDept="$alias.dept_id IS NULL OR $alias.dept_id=?";
        $department=$hasLists?"COALESCE((SELECT MAX(COALESCE(d.dept_id=?,0)) FROM $deps d WHERE d.$id=$alias.$id),$legacyDept)":$legacyDept;
        if($hasLists)$args[]=$dept;$args[]=$dept;
        if($program!==null){
            $programSql=$hasLists?"COALESCE((SELECT MAX(p.program_code=?) FROM $progs p WHERE p.$id=$alias.$id),$alias.program=? OR $alias.program='ALL')":"($alias.program=? OR $alias.program='ALL')";
            if($hasLists)$args[]=$program;$args[]=$program;
            if($kind==='announcement'&&$hasLists){$programSql="($programSql OR (EXISTS(SELECT 1 FROM $deps d WHERE d.$id=$alias.$id) AND NOT EXISTS(SELECT 1 FROM $progs p JOIN programs sp ON sp.program_code=p.program_code WHERE p.$id=$alias.$id AND sp.dept_id=?)))";$args[]=$dept;}
        }else{
            $programSql=$hasLists?"COALESCE((SELECT MAX(EXISTS(SELECT 1 FROM programs sp WHERE sp.program_code=p.program_code AND sp.dept_id=?)) FROM $progs p WHERE p.$id=$alias.$id),$alias.program='ALL' OR EXISTS(SELECT 1 FROM programs sp WHERE sp.program_code=$alias.program AND sp.dept_id=?))":"($alias.program='ALL' OR EXISTS(SELECT 1 FROM programs sp WHERE sp.program_code=$alias.program AND sp.dept_id=?))";
            if($hasLists)$args[]=$dept;$args[]=$dept;
        }
        $condition=" AND ($department) AND ($programSql)";
        if($kind==='event'){
            try{$this->db->query('SELECT audience_group FROM events LIMIT 0');$group=isset($this->departments[$dept])?eventDepartmentGroup($this->departments[$dept]):'';$condition.=" AND ($alias.audience_group='all' OR $alias.audience_group=?)";$args[]=$group;}catch(PDOException $e){}
        }
        return [$condition,$args];
    }

    private function announcements(?string $program, ?int $dept, bool $inferred): void
    {
        $limit = 5; $rows = []; $label = 'Latest published announcements';
        try {
            $sql = "SELECT a.title, a.slug, a.content, a.program, a.is_pinned, c.category_name,
                           COALESCE(a.published_at, a.created_at) AS posted
                      FROM announcements a LEFT JOIN categories c ON c.category_id = a.category_id
                     WHERE a.status = 'published'";
            $args = [];
            if ($program !== null) { $sql .= ' AND a.program = ?'; $args[] = $program; }
            elseif ($dept !== null) { $sql .= ' AND a.dept_id = ?'; $args[] = $dept; }
            $sql .= ' ORDER BY posted DESC LIMIT ' . $limit;
            $st = $this->db->prepare($sql); $st->execute($args);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            if ($program !== null) { $label .= " tagged for $program"; }
            // inferred-from-page scope with nothing found: fall back to school-wide, clearly labelled
            if (!$rows && $program !== null && $inferred) {
                $st = $this->db->prepare("SELECT a.title, a.slug, a.content, a.program, a.is_pinned, c.category_name,
                        COALESCE(a.published_at, a.created_at) AS posted
                      FROM announcements a LEFT JOIN categories c ON c.category_id = a.category_id
                     WHERE a.status = 'published' AND a.program='ALL' AND a.dept_id IS NULL AND NOT EXISTS(SELECT 1 FROM announcement_departments d WHERE d.announcement_id=a.announcement_id) AND NOT EXISTS(SELECT 1 FROM announcement_programs p WHERE p.announcement_id=a.announcement_id) ORDER BY posted DESC LIMIT $limit");
                $st->execute();
                $rows = $st->fetchAll(PDO::FETCH_ASSOC);
                $label = "No announcements are tagged for $program; these are the latest school-wide/other announcements";
            }
        } catch (Throwable $e) { $this->dbFail($e); }

        if ($rows) {
            $out = [];
            foreach ($rows as $n => $r) {
                $url = gncbot_announcement_url((string)$r['slug']);
                $this->allowed[$url] = true;
                $out[] = ($n + 1) . '. "' . $this->clean((string)$r['title'], 120) . '"'
                    . ($r['category_name'] ? ' [' . $r['category_name'] . ']' : '')
                    . ' - program tag: ' . $r['program'] . ' - posted ' . $this->fmtDate((string)$r['posted'])
                    . ($r['is_pinned'] ? ' (pinned)' : '') . ' - URL: ' . $url
                    . "\n   Summary: " . $this->clean((string)$r['content'], 220);
                if ($n === 0) { $this->addLink('Read: ' . $this->clean((string)$r['title'], 40), $url); }
            }
            $this->addBlock($label . ' (website announcements)', implode("\n", $out));
        } elseif ($program !== null) {
            $this->addBlock("Announcements tagged for $program", "(none published)");
        }

        // Official Facebook posts are shown as announcements on the homepage; no program tag exists for them.
        if ($program === null) { $this->facebookPosts(5); }
        $this->link('news_announcements');
    }

    private function facebookPosts(int $limit): void
    {
        try {
            $st = $this->db->query(
                "SELECT f.message, f.permalink_url, f.created_time, f.is_pinned, c.category_name
                   FROM fb_posts_cache f LEFT JOIN categories c ON c.category_id = f.category_id
               ORDER BY f.created_time DESC LIMIT " . (int)$limit
            );
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $n => $r) {
                $url = (string)$r['permalink_url'];
                if ($url !== '' && preg_match('#^https://(www\.)?facebook\.com/#', $url)) { $this->allowed[$url] = true; } else { $url = ''; }
                $out[] = ($n + 1) . '. ' . ($r['category_name'] ? '[' . $r['category_name'] . '] ' : '')
                    . 'posted ' . $this->fmtDate((string)$r['created_time']) . ($r['is_pinned'] ? ' (pinned)' : '') . ($url ? ' - URL: ' . $url : '')
                    . "\n   Text: " . $this->clean((string)$r['message'], 320);
            }
            if ($out) { $this->addBlock('Latest posts from the official GNC Facebook page (shown as announcements on GNCILink)', implode("\n", $out)); }
        } catch (Throwable $e) { $this->dbFail($e); }
    }

    private function events(?string $program, ?int $dept, bool $inferred, string $q): void
    {
        $today = date('Y-m-d 00:00:00');
        $base = "SELECT e.title, e.location, e.start_date, e.end_date, e.program, c.category_name
                   FROM events e LEFT JOIN " . eventCategoryTable($this->db) . " c ON c.category_id = e.category_id
                  WHERE e.status = 'published'";
        $up = []; $past = [];
        try {
            $filter = $program !== null ? ' AND e.program = ?' : '';
            $args   = $program !== null ? [$today, $program] : [$today];
            // upcoming OR still running (multi-day) - the homepage calendar uses the same overlap idea
            $st = $this->db->prepare($base . " AND COALESCE(e.end_date, e.start_date) >= ?" . $filter . ' ORDER BY e.start_date ASC LIMIT 6');
            $st->execute($args); $up = $st->fetchAll(PDO::FETCH_ASSOC);

            if (!$up || preg_match('/\b(latest|recent|past|previous|last)\b/u', $q)) {
                $st = $this->db->prepare($base . " AND COALESCE(e.end_date, e.start_date) < ?" . $filter . ' ORDER BY e.start_date DESC LIMIT 3');
                $st->execute($args); $past = $st->fetchAll(PDO::FETCH_ASSOC);
            }
            // page-inferred program with nothing at all: show school-wide instead, labelled
            if ($program !== null && $inferred && !$up && !$past) {
                $st = $this->db->prepare($base . " AND COALESCE(e.end_date, e.start_date) >= ? AND e.program='ALL' AND e.dept_id IS NULL AND NOT EXISTS(SELECT 1 FROM event_departments d WHERE d.event_id=e.event_id) AND NOT EXISTS(SELECT 1 FROM event_programs p WHERE p.event_id=e.event_id) ORDER BY e.start_date ASC LIMIT 6");
                $st->execute([$today]); $up = $st->fetchAll(PDO::FETCH_ASSOC);
                $note = "No events are tagged for $program; showing school-wide/other upcoming events";
            }
        } catch (Throwable $e) { $this->dbFail($e); return; }

        $fmt = function (array $r): string {
            $s = '"' . $this->clean((string)$r['title'], 100) . '"'
               . ($r['category_name'] ? ' [' . $r['category_name'] . ']' : '')
               . ' - ' . $this->fmtRange((string)$r['start_date'], $r['end_date'] ?: null)
               . ($r['location'] ? ' - at ' . $this->clean((string)$r['location'], 80) : '')
               . ' - program tag: ' . $r['program'];
            return $s;
        };
        $scope = $program !== null ? " tagged for $program" : '';
        if ($up) {
            $this->addBlock(($note ?? "Upcoming/ongoing published events$scope"), implode("\n", array_map(fn($r, $n) => ($n + 1) . '. ' . $fmt($r), $up, array_keys($up))));
        } else {
            $this->addBlock("Upcoming events$scope", '(none - there are no upcoming published events)');
        }
        if ($past) {
            $this->addBlock("Most recent PAST events$scope (already happened)", implode("\n", array_map(fn($r, $n) => ($n + 1) . '. ' . $fmt($r), $past, array_keys($past))));
        }
        if ($program !== null) { $u = gncbot_program_events_url($program); $this->allowed[$u] = true; $this->addLink($program . ' events', $u); }
        else { $this->link('events'); }
    }

    private function news(): void
    {
        try {
            $st = $this->db->query(
                "SELECT n.title, n.slug, n.content, n.author, COALESCE(n.published_at, n.created_at) AS posted
                   FROM news n WHERE n.status = 'published' ORDER BY posted DESC LIMIT 3"
            );
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $n => $r) {
                $url = gncbot_news_url((string)$r['slug']); $this->allowed[$url] = true;
                $out[] = ($n + 1) . '. "' . $this->clean((string)$r['title'], 120) . '" - posted ' . $this->fmtDate((string)$r['posted'])
                       . ' - URL: ' . $url . "\n   Summary: " . $this->clean((string)$r['content'], 200);
            }
            if ($out) { $this->addBlock('Latest published news articles', implode("\n", $out)); $this->link('news_announcements'); }
        } catch (Throwable $e) { $this->dbFail($e); }
    }

    private function pageSections(array $slugs, string $title): void
    {
        try {
            $in = implode(',', array_fill(0, count($slugs), '?'));
            $st = $this->db->prepare(
                "SELECT s.title, s.subtitle, s.content, p.slug
                   FROM page_sections s JOIN pages p ON p.page_id = s.page_id
                  WHERE p.status = 'active' AND s.status = 'published' AND p.slug IN ($in)
               ORDER BY p.display_order, s.display_order"
            );
            $st->execute($slugs);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $txt = $this->clean((string)$r['content'], 900);
                if ($txt !== '') { $out[] = ($r['title'] ?: 'Section') . ': ' . $txt; }
            }
            if ($out) { $this->addBlock($title . ' (official GNCILink page content)', implode("\n", $out)); }
        } catch (Throwable $e) { $this->dbFail($e); }
        $key = str_contains($slugs[0], 'vision') ? 'vision_mission' : 'about';
        $this->link($key);
    }

    private function people(string $q): void
    {
        try {
            $want = [];
            if (preg_match('/\b(trustees?|chairman|chairwoman)\b/u', $q)) { $want[] = 'board-of-trustees'; }
            if (preg_match('/\b(officers?|treasurer|secretary)\b/u', $q))  { $want[] = 'corporate-officers'; }
            if (preg_match('/\b(deans?|principal|president|administrat\w+|head|librarian)\b/u', $q) || !$want) { $want[] = 'board-of-administration'; }
            $in = implode(',', array_fill(0, count($want), '?'));
            $st = $this->db->prepare(
                "SELECT s.title AS section, p.name, p.role
                   FROM admin_people p JOIN admin_sections s ON s.section_key = p.section_key
                  WHERE p.section_key IN ($in) ORDER BY s.display_order, p.display_order"
            );
            $st->execute($want);
            $by = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $by[$r['section']][] = $r['name'] . ' - ' . $this->clean((string)$r['role'], 110); }
            $out = [];
            foreach ($by as $sec => $list) { $out[] = $sec . ":\n  - " . implode("\n  - ", $list); }
            if ($out) { $this->addBlock('School leadership (Administration page)', implode("\n", $out)); }
        } catch (Throwable $e) { $this->dbFail($e); }
        $this->link('administration');
    }

    private function sports(): void
    {
        require_once __DIR__ . '/../../components/athletics-sports-manager.php';
        $content = athleticsSportsContent($this->db);
        $lines = [];

        if (!empty($content['texts']['programs_title']) || !empty($content['texts']['programs_description'])) {
            $lines[] = ($content['texts']['programs_title'] ?? 'Our Sports Programs') . ': ' . ($content['texts']['programs_description'] ?? '');
        }

        if (!empty($content['sports'])) {
            $sportList = [];
            foreach ($content['sports'] as $s) {
                $name = trim((string)($s['name'] ?? ''));
                $type = trim((string)($s['type'] ?? ''));
                if ($name === '') continue;
                $sportList[] = $type !== '' ? "$name ($type)" : $name;
            }
            if ($sportList) {
                $lines[] = 'Sports programs offered at GNC: ' . implode(', ', $sportList) . '.';
            }
        }

        if (!empty($content['teams'])) {
            $teamList = [];
            foreach ($content['teams'] as $t) {
                $tname = trim((string)($t['name'] ?? ''));
                if ($tname !== '') $teamList[] = $tname;
            }
            if ($teamList) {
                $lines[] = ($content['texts']['teams_title'] ?? 'GNCI Varsity Teams') . ': ' . implode(', ', $teamList) . '.';
            }
        }

        if (!empty($content['facilities'])) {
            $facList = [];
            foreach ($content['facilities'] as $f) {
                $fname = trim((string)($f['name'] ?? ''));
                if ($fname !== '') $facList[] = $fname;
            }
            if ($facList) {
                $lines[] = 'Athletic Facilities: ' . implode(', ', $facList) . '.';
            }
        }

        $lines[] = 'Sports Office & Tryouts: Sports Office, Tanjangco Hall, 1st Floor, Room 100 (Coordinator: Eduardo V. Gozun Jr., Phone: (045) 900-4473, Email: info@gnc.edu.ph).';
        $lines[] = 'Athletics & Sports page: ' . ($this->pages['athletics_sports']['url'] ?? gncbot_url('/pages/student%20life/athletics-sports.php'));

        $this->addBlock('Athletics and Sports Programs at Guagua National Colleges (GNC)', implode("\n", $lines));
        $this->link('athletics_sports');
    }

    private function offices(string $q, bool $contactOnly): void
    {
        $syn = ['cashier' => 'business office', 'payment' => 'payment', 'fee' => 'payment', 'fees' => 'payment', 'tuition' => 'payment',
                'scholarship' => 'scholarship', 'osa' => 'student affairs', 'nurse' => 'clinic', 'doctor' => 'clinic', 'medical' => 'clinic',
                'health' => 'clinic', 'counselor' => 'guidance', 'counseling' => 'guidance', 'enroll' => 'enrollment', 'enrolment' => 'enrollment',
                'admission' => 'admission', 'requirements' => 'records', 'schedule' => 'records', 'uniform' => 'uniform', 'id' => 'id printing',
                'parking' => 'parking', 'guard' => 'security', 'computer' => 'computer', 'books' => 'book', 'transcript' => 'records', 'tor' => 'records'];
        $stop = array_flip(['what','where','when','which','who','how','the','and','for','are','you','can','does','have','has','with','from','tell','about','please','there','their','gnc','school','college','open','hours','contact','phone','number','email','office','offices','services','service','student','location','located','is','of','in','to','a','an','me','my','do','i']);
        $tokens = [];
        foreach (explode(' ', $q) as $t) {
            if ($t === '' || isset($stop[$t])) { continue; }
            $tokens[] = $syn[$t] ?? $t;
        }
        try {
            $rows = $this->db->query(
                "SELECT *
                   FROM admin_offices ORDER BY display_order"
            )->fetchAll(PDO::FETCH_ASSOC);
            $rows = contentListsHydrate($this->db, 'office_services', $rows);
            $legacy = $this->db->query("SELECT office_name, email, contact_no AS phone, location, office_hours AS hours, description AS services FROM offices")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($legacy as $l) { $rows[] = $l + ['head_name' => '', 'head_role' => '']; }
        } catch (Throwable $e) { $this->dbFail($e); return; }
        if (!$rows) { return; }

        $scored = [];
        foreach ($rows as $r) {
            $name = mb_strtolower((string)$r['office_name']);
            $hay  = mb_strtolower($r['office_name'] . ' ' . ($r['head_role'] ?? '') . ' ' . ($r['services'] ?? ''));
            $s = 0;
            foreach ($tokens as $t) {
                if (mb_strlen($t) < 3 && $t !== 'id') { continue; }
                if (str_contains($name, $t)) { $s += 3; } elseif (str_contains($hay, $t)) { $s += 1; }
            }
            if ($s > 0) { $scored[] = [$s, $r]; }
        }
        usort($scored, fn($a, $b) => $b[0] <=> $a[0]);
        $top = array_slice($scored, 0, 3);

        if ($top && $top[0][0] >= 1) {
            $out = [];
            foreach ($top as [$s, $r]) {
                if ($s < $top[0][0] - 1 && count($out) >= 1) { continue; }
                $svc = array_filter(array_map('trim', preg_split('/\R|\\\\r\\\\n/u', (string)$r['services']) ?: []));
                $out[] = '- ' . $r['office_name']
                    . ($r['head_name'] ? ' | Head: ' . $r['head_name'] . ($r['head_role'] ? ' (' . $this->clean((string)$r['head_role'], 80) . ')' : '') : '')
                    . ($r['phone'] ? ' | Phone: ' . $r['phone'] : '')
                    . ($r['email'] ? ' | Email: ' . $r['email'] : '')
                    . ($r['location'] ? ' | Location on campus: ' . $r['location'] : '')
                    . ($r['hours'] ? ' | Hours: ' . $this->oneLine((string)$r['hours']) : '')
                    . ($svc ? ' | Services: ' . implode('; ', array_slice($svc, 0, 8)) : '');
            }
            $this->addBlock('Matching GNC offices (Student Services / Administration)', implode("\n", $out));
        } elseif (!$contactOnly || !$tokens) {
            // Generic "what offices / services exist" question: compact directory
            $out = array_map(fn($r) => '- ' . $r['office_name'] . ($r['location'] ? ' (' . $r['location'] . ')' : ''), $rows);
            $this->addBlock('Directory of GNC offices (ask about a specific office for its phone, email, hours and services)', implode("\n", $out));
        }
        $this->link('student_services');
        $this->link('contact');
    }

    private function location(): void
    {
        $i = $this->inst;
        $this->addBlock('Campus location and general contact',
            'Institution: ' . $i['name'] . "\nAddress: " . $i['location'] . "\nGeneral office hours: " . $i['hours'] .
            "\nGeneral phone: " . $i['phone'] . "\nGeneral email: " . $i['email'] .
            "\n(The interactive Campus Navigator on GNCILink shows buildings and offices on campus.)");
        $this->link('campus_navigator');
        $this->link('contact');
        $this->link('facebook');
    }

    /** Last resort: LIKE search over public text so odd questions can still hit real content. */
    private function keywordSearch(string $q): void
    {
        $stop = array_flip(['what','where','when','which','who','how','the','and','for','are','you','can','does','have','has','with','from','tell','about','please','there','their','gnc','guagua','national','colleges','school','is','of','in','to','a','an','me','my','do','i','any','information','info','know']);
        $kw = [];
        foreach (explode(' ', $q) as $t) {
            if (mb_strlen($t) >= 4 && !isset($stop[$t])) { $kw[$t] = true; }
        }
        $kw = array_slice(array_keys($kw), 0, 3);
        if (!$kw) { return; }

        $like = fn(string $col) => '(' . implode(' OR ', array_fill(0, count($kw), "$col LIKE ?")) . ')';
        $args = array_map(fn($k) => '%' . addcslashes($k, '%_\\') . '%', $kw);
        try {
            $st = $this->db->prepare("SELECT title, slug, content, COALESCE(published_at, created_at) AS posted FROM announcements
                WHERE status='published' AND (" . $like('title') . ' OR ' . $like('content') . ') ORDER BY posted DESC LIMIT 3');
            $st->execute(array_merge($args, $args));
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $url = gncbot_announcement_url((string)$r['slug']); $this->allowed[$url] = true;
                $out[] = '- Announcement "' . $this->clean((string)$r['title'], 100) . '" (' . $this->fmtDate((string)$r['posted']) . ') URL: ' . $url . ' - ' . $this->clean((string)$r['content'], 180);
            }
            $st = $this->db->prepare("SELECT title, slug, content, COALESCE(published_at, created_at) AS posted FROM news
                WHERE status='published' AND (" . $like('title') . ' OR ' . $like('content') . ') ORDER BY posted DESC LIMIT 2');
            $st->execute(array_merge($args, $args));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $url = gncbot_news_url((string)$r['slug']); $this->allowed[$url] = true;
                $out[] = '- News "' . $this->clean((string)$r['title'], 100) . '" (' . $this->fmtDate((string)$r['posted']) . ') URL: ' . $url . ' - ' . $this->clean((string)$r['content'], 180);
            }
            $st = $this->db->prepare('SELECT message, permalink_url, created_time FROM fb_posts_cache WHERE ' . $like('message') . ' ORDER BY created_time DESC LIMIT 2');
            $st->execute($args);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $url = (string)$r['permalink_url'];
                if (preg_match('#^https://(www\.)?facebook\.com/#', $url)) { $this->allowed[$url] = true; } else { $url = ''; }
                $out[] = '- Facebook post (' . $this->fmtDate((string)$r['created_time']) . ')' . ($url ? ' URL: ' . $url : '') . ' - ' . $this->clean((string)$r['message'], 200);
            }
            $st = $this->db->prepare('SELECT question, answer FROM faqs WHERE ' . $like('question') . ' OR ' . $like('answer') . ' ORDER BY display_order LIMIT 2');
            $st->execute(array_merge($args, $args));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[] = '- FAQ: Q: ' . $this->clean((string)$r['question'], 120) . ' A: ' . $this->clean((string)$r['answer'], 260);
            }
            if ($out) { $this->addBlock('Possibly relevant published GNCILink content (keyword match: ' . implode(', ', $kw) . ')', implode("\n", $out)); }
        } catch (Throwable $e) { $this->dbFail($e); }
    }

    // ---------------------------------------------------------------- helpers

    private function link(string $key): void
    {
        $p = $this->pages[$key] ?? null;
        if (is_array($p)) { $this->addLink($p['label'], $p['url']); }
    }

    private function addLink(string $label, string $url): void
    {
        if (!isset($this->links[$url])) { $this->links[$url] = ['label' => $label, 'url' => $url]; }
        $this->allowed[$url] = true;
    }

    private function addBlock(string $title, string $body): void
    {
        $this->blocks[] = "### $title\n$body\n";
    }

    private function joinBlocks(): string
    {
        $out = ''; $len = 0;
        foreach ($this->blocks as $b) {
            if ($len + strlen($b) > self::MAX_CONTEXT_CHARS) {
                $room = self::MAX_CONTEXT_CHARS - $len;
                if ($room > 400) { $out .= mb_strcut($b, 0, $room) . "\n[truncated]\n"; }
                break;
            }
            $out .= $b . "\n"; $len += strlen($b) + 1;
        }
        return $out;
    }

    private function dbFail(Throwable $e): void
    {
        $this->dbErrors++;
        error_log('[gncbot] query failed: ' . $e->getMessage());
    }

    /** Strip HTML/entities/control chars and angle brackets (prompt-delimiter safety), then trim. */
    private function clean(string $s, int $max): string
    {
        $s = html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $s = preg_replace('/[\x00-\x1F\x7F<>]+/u', ' ', $s) ?? $s;
        $s = trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
        return mb_strlen($s) > $max ? rtrim(mb_substr($s, 0, $max)) . '...' : $s;
    }

    private function oneLine(string $s): string
    {
        return trim(preg_replace('/\s*(\R|\\\\r\\\\n)\s*/u', '; ', $s) ?? $s);
    }

    private function fmtDate(string $dt): string
    {
        $t = strtotime($dt);
        return $t ? date('M j, Y', $t) : $dt;
    }

    private function fmtRange(string $start, ?string $end): string
    {
        $s = strtotime($start);
        if (!$s) { return 'date not set'; }
        $hasTime = fn(int $t) => date('H:i:s', $t) !== '00:00:00';
        $out = date('D, M j, Y', $s) . ($hasTime($s) ? ', ' . date('g:i A', $s) : '');
        if ($end && ($e = strtotime($end)) && $e !== $s) {
            $out .= date('Y-m-d', $e) === date('Y-m-d', $s)
                ? ' to ' . date('g:i A', $e)
                : ' to ' . date('D, M j, Y', $e) . ($hasTime($e) ? ', ' . date('g:i A', $e) : '');
        }
        return $out;
    }
}
