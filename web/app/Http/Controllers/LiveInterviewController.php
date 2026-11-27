<?php

namespace App\Http\Controllers;

use App\Models\InterviewSession;
use App\Models\TranscriptSegment;
use App\Services\AnswerBuilder;
use App\Services\Asr\ServiceAuth;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

/**
 * Continuous-interview mode (ADR-007): one stream for the whole session.
 * The browser saves as it goes — segments every couple of seconds, raw PCM
 * every few seconds — so a crash loses at most the tail. finish() wraps the
 * PCM into a WAV and derives per-question answers from candidate segments.
 */
class LiveInterviewController extends Controller
{
    public function show(InterviewSession $interviewSession): View|RedirectResponse
    {
        $this->authorize('update', $interviewSession);

        if (! $interviewSession->hasConsent()) {
            return redirect()->route('recording.consent', $interviewSession);
        }

        $interviewSession->load('candidate.jobOpening.criteria.questions');
        if ($interviewSession->recording_mode !== 'interview') {
            $interviewSession->update(['recording_mode' => 'interview']);
        }

        $questions = $interviewSession->candidate->jobOpening->criteria
            ->flatMap(fn ($c) => $c->questions->map(fn ($q) => ['id' => $q->id, 'text' => $q->text, 'criterion' => $c->name]))
            ->values();

        $lastSeq = (int) $interviewSession->transcriptSegments()->max('client_seq');

        return view('recording.live', [
            'session' => $interviewSession,
            'questions' => $questions,
            'lastSeq' => $lastSeq,
            'asr' => [
                'ws' => ServiceAuth::streamUrl($interviewSession),
                'http' => config('services.asr.public_http'),
                'use_prompt' => config('services.asr.use_prompt'),
                'language' => 'id',
                'trigger_phrases' => config('services.asr.trigger_phrases'),
            ],
            'maxMinutes' => intdiv(ServiceAuth::maxMs($interviewSession), 60_000),
        ]);
    }

    /** Batch of transcript events from the browser. Upsert by client_seq so retries are harmless. */
    public function segments(Request $request, InterviewSession $interviewSession): JsonResponse
    {
        $this->authorize('update', $interviewSession);

        $data = $request->validate([
            'segments' => ['present', 'array', 'max:500'],
            'segments.*.client_seq' => ['required', 'integer', 'min:1'],
            'segments.*.text' => ['present', 'nullable', 'string'],
            'segments.*.is_final' => ['required', 'boolean'],
            'segments.*.speaker' => ['nullable', 'string', 'max:16'],
            'segments.*.speaker_similarity' => ['nullable', 'numeric'],
            'segments.*.question_id' => ['nullable', 'integer'],
            'segments.*.start_ms' => ['required', 'integer', 'min:0'],
            'segments.*.end_ms' => ['required', 'integer', 'min:0'],
            'segments.*.chunk_received_at' => ['nullable', 'numeric'],
            'segments.*.inference_started_at' => ['nullable', 'numeric'],
            'segments.*.inference_ended_at' => ['nullable', 'numeric'],
            'segments.*.emitted_at' => ['nullable', 'numeric'],
            'segments.*.latency_ms' => ['nullable', 'integer', 'min:0'],
            'segments.*.e2e_latency_ms' => ['nullable', 'integer', 'min:0'],
            'segments.*.audio_duration_ms' => ['nullable', 'integer', 'min:0'],
            'segments.*.real_time_factor' => ['nullable', 'numeric', 'min:0'],
            'segments.*.confidence' => ['nullable', 'numeric'],
        ]);

        $validQuestionIds = $interviewSession->candidate->jobOpening->questions()->pluck('questions.id')->all();
        $toTime = fn ($epoch) => $epoch === null ? null
            : Carbon::createFromTimestampMs((int) round(((float) $epoch) * 1000))->format('Y-m-d H:i:s.v');

        $saved = 0;
        foreach ($data['segments'] as $s) {
            $qid = $s['question_id'] ?? null;
            TranscriptSegment::updateOrCreate(
                ['interview_session_id' => $interviewSession->id, 'client_seq' => $s['client_seq']],
                [
                    'text' => (string) ($s['text'] ?? ''),
                    'is_final' => (bool) $s['is_final'],
                    'speaker' => $s['speaker'] ?? null,
                    'speaker_similarity' => $s['speaker_similarity'] ?? null,
                    'question_id' => in_array($qid, $validQuestionIds, true) ? $qid : null,
                    'start_ms' => (int) $s['start_ms'],
                    'end_ms' => (int) $s['end_ms'],
                    'confidence' => $s['confidence'] ?? null,
                    'chunk_received_at' => $toTime($s['chunk_received_at'] ?? null),
                    'inference_started_at' => $toTime($s['inference_started_at'] ?? null),
                    'inference_ended_at' => $toTime($s['inference_ended_at'] ?? null),
                    'emitted_at' => $toTime($s['emitted_at'] ?? null),
                    'latency_ms' => $s['latency_ms'] ?? null,
                    'e2e_latency_ms' => $s['e2e_latency_ms'] ?? null,
                    'audio_duration_ms' => $s['audio_duration_ms'] ?? null,
                    'real_time_factor' => $s['real_time_factor'] ?? null,
                ],
            );
            $saved++;
        }

        if ($interviewSession->status === 'draft') {
            $interviewSession->update(['status' => 'recording', 'started_at' => now()]);
        }

        return response()->json(['ok' => true, 'saved' => $saved]);
    }

    /** Raw Int16 PCM bytes appended to the session's .pcm file (wrapped into a WAV at finish). */
    public function audio(Request $request, InterviewSession $interviewSession): JsonResponse
    {
        $this->authorize('update', $interviewSession);

        $bytes = $request->getContent();
        abort_if($bytes === '' || strlen($bytes) > 20 * 1024 * 1024, 422, 'Empty or oversized audio chunk.');

        $path = $this->pcmPath($interviewSession);
        Storage::makeDirectory(dirname($path));
        $full = Storage::path($path);

        // Same budget as the ASR service (16 kHz int16 = 32 bytes per ms), plus slack for the
        // seconds between the service's limit message and the browser stopping.
        $maxBytes = (ServiceAuth::maxMs($interviewSession) + config('hirenote.audio_slack_seconds') * 1000) * 32;
        clearstatcache(true, $full);
        if ((is_file($full) ? filesize($full) : 0) + strlen($bytes) > $maxBytes) {
            return response()->json(['message' => 'Batas durasi rekaman sesi ini tercapai; audio tidak disimpan lagi. Akhiri wawancara.'], 413);
        }
        file_put_contents($full, $bytes, FILE_APPEND | LOCK_EX);

        return response()->json(['ok' => true, 'bytes' => filesize($full)]);
    }

    /**
     * End of interview: wrap PCM into a WAV, derive answers, mark ready for review.
     * Idempotent: a retry after a lost response must not fail or change a finished session.
     */
    public function finish(Request $request, InterviewSession $interviewSession, AnswerBuilder $builder): JsonResponse
    {
        $this->authorize('update', $interviewSession);

        if (! in_array($interviewSession->status, ['draft', 'recording'], true)) {
            return response()->json(['ok' => true, 'already_finished' => true, 'redirect' => route('interview-sessions.show', $interviewSession)]);
        }

        $data = $request->validate([
            'asr_model' => ['nullable', 'string', 'max:64'],
            'speaker_model' => ['nullable', 'string', 'max:96'],
            'duration_ms' => ['nullable', 'integer', 'min:0'],
        ]);

        // Duration is measured here, never taken from the browser: from the stored audio, or when
        // no audio arrived, from the last transcript segment. The client's number is ignored.
        $pcm = $this->pcmPath($interviewSession);
        $audioPath = null;
        $durationMs = null;
        if (Storage::exists($pcm)) {
            $audioPath = "recordings/{$interviewSession->id}/session.wav";
            $this->wrapPcmAsWav(Storage::path($pcm), Storage::path($audioPath), 16000);
            Storage::delete($pcm);
            $durationMs = (int) ((Storage::size($audioPath) - 44) / 2 / 16000 * 1000);
        } elseif ($interviewSession->audio_path && Storage::exists($interviewSession->audio_path)) {
            $durationMs = $interviewSession->audio_duration_ms;
        } else {
            $durationMs = $interviewSession->transcriptSegments()->max('end_ms');
        }

        $interviewSession->update([
            'audio_path' => $audioPath ?? $interviewSession->audio_path,
            'audio_duration_ms' => $durationMs,
            'asr_model' => $data['asr_model'] ?? $interviewSession->asr_model,
            'speaker_model' => $data['speaker_model'] ?? $interviewSession->speaker_model,
            'status' => 'ready_for_review',
            'ended_at' => now(),
        ]);

        $result = $builder->build($interviewSession->fresh());

        return response()->json(['ok' => true, 'redirect' => route('interview-sessions.show', $interviewSession), ...$result]);
    }

    /** Re-derive answers after segments were relabelled or moved by hand. */
    public function rebuild(InterviewSession $interviewSession, AnswerBuilder $builder): RedirectResponse
    {
        $this->authorize('update', $interviewSession);
        $result = $builder->build($interviewSession);

        return back()->with('status', "Jawaban dibangun ulang: {$result['answers']} pertanyaan terisi, {$result['unassigned']} segmen belum punya pertanyaan.");
    }

    /**
     * Throw away a bad take. Deletes this session's transcript segments,
     * derived answers and audio, then puts the session back to draft so the
     * same candidate/questions can be recorded again without setting up a new
     * session. Works for both recording modes — all audio for a session lives
     * under recordings/{id}.
     *
     * Kept on purpose: consent (already given for this session) and manual
     * assessments (someone's own work; the page warns if any exist).
     * Refused on approved sessions — that is a finished record, not a take.
     */
    public function reset(InterviewSession $interviewSession): RedirectResponse
    {
        $this->authorize('update', $interviewSession);
        abort_if($interviewSession->status === 'approved', 403, 'Sesi yang sudah disetujui tidak bisa direkam ulang.');
        if ($interviewSession->resetsLeft(request()->user()) === 0) {
            return back()->with('status', 'Batas "Ulangi rekaman" untuk sesi ini ('.config('hirenote.max_resets').' kali) sudah habis. Hubungi admin bila rekaman memang perlu diulang.');
        }

        $answerIds = $interviewSession->answers()->pluck('id')->all();
        $segmentQuery = fn () => TranscriptSegment::where(function ($q) use ($interviewSession, $answerIds) {
            $q->where('interview_session_id', $interviewSession->id);
            if ($answerIds) {
                $q->orWhereIn('answer_id', $answerIds);
            }
        });
        $counts = ['segments' => $segmentQuery()->count(), 'answers' => count($answerIds)];

        DB::transaction(function () use ($interviewSession, $segmentQuery) {
            $segmentQuery()->delete();
            $interviewSession->answers()->delete();        // evidence_quotes cascade
            $interviewSession->analysisResult()->delete();
            $interviewSession->increment('reset_count');   // also the next take's id in the ASR stream token
            $interviewSession->forceFill(['audio_purged_at' => null]);   // a new take is new audio, with its own retention
            $interviewSession->update([
                'status' => 'draft',
                'audio_path' => null,
                'audio_duration_ms' => null,
                'asr_model' => null,
                'speaker_model' => null,
                'started_at' => null,
                'ended_at' => null,
            ]);
        });

        // Files are not transactional, so only after the rows are certainly gone.
        Storage::deleteDirectory("recordings/{$interviewSession->id}");

        return redirect()->route('interview-sessions.show', $interviewSession)->with(
            'status',
            "Rekaman dihapus: {$counts['segments']} segmen dan {$counts['answers']} jawaban. Sesi kembali ke draf dan siap direkam ulang."
        );
    }

    /** Human correction of one segment: which question, which speaker. */
    public function updateSegment(Request $request, TranscriptSegment $segment, AnswerBuilder $builder): RedirectResponse
    {
        $session = $segment->interviewSession;
        abort_unless($session, 404);
        $this->authorize('update', $session);

        $data = $request->validate([
            'question_id' => ['nullable', 'integer'],
            'speaker' => ['nullable', 'in:interviewer,candidate,unknown'],
        ]);

        $valid = $session->candidate->jobOpening->questions()->pluck('questions.id')->all();
        $qid = $data['question_id'] ?? null;
        $segment->update([
            'question_id' => in_array($qid, $valid, true) ? $qid : null,
            'question_reason' => 'edited',
            'speaker' => $data['speaker'] ?? $segment->speaker,
            'speaker_edited' => isset($data['speaker']) && $data['speaker'] !== $segment->getOriginal('speaker') ? true : $segment->speaker_edited,
        ]);
        $builder->build($session);

        return back()->with('status', 'Segmen diperbarui dan jawaban dibangun ulang.');
    }

    // ------------------------------------------------------------------ helpers

    private function pcmPath(InterviewSession $session): string
    {
        return "recordings/{$session->id}/session.pcm";
    }

    private function wrapPcmAsWav(string $pcmFile, string $wavFile, int $sampleRate): void
    {
        $dataSize = filesize($pcmFile);
        $header = pack('A4VA4A4VvvVVvvA4V',
            'RIFF', 36 + $dataSize, 'WAVE',
            'fmt ', 16, 1, 1, $sampleRate, $sampleRate * 2, 2, 16,
            'data', $dataSize,
        );
        $out = fopen($wavFile, 'wb');
        fwrite($out, $header);
        $in = fopen($pcmFile, 'rb');
        stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);
    }
}
