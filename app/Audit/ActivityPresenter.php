<?php

namespace App\Audit;

use App\Models\DocumentActivity;

/**
 * Turns an activity into sentences people read at the bottom of a
 * document (spec §4.5), e.g. "Shilan changed Status from Draft to Paid".
 */
class ActivityPresenter
{
    public function who(DocumentActivity $activity): string
    {
        return $activity->user?->name ?? __('Zanix');
    }

    /** @return list<string> the main sentence first, details after */
    public function lines(DocumentActivity $activity): array
    {
        $who = $this->who($activity);
        $d = $activity->details ?? [];

        return match (Activity::tryFrom($activity->action)) {
            Activity::Created => [__(':user created this', ['user' => $who])],
            Activity::Submitted => [__(':user submitted this', ['user' => $who])],
            Activity::Cancelled => [__(':user cancelled this', ['user' => $who])],
            Activity::Amended => [__(':user created this as a corrected copy of :name', ['user' => $who, 'name' => $d['from'] ?? '?'])],
            Activity::Deleted => [__(':user deleted this', ['user' => $who])],
            Activity::Printed => [__(':user printed this', ['user' => $who]).$this->suffix($d, ['format', 'language'])],
            Activity::Emailed => [__(':user emailed this to :to', ['user' => $who, 'to' => $d['to'] ?? '?'])],
            Activity::SentWhatsApp => [__(':user sent this via WhatsApp to :to', ['user' => $who, 'to' => $d['to'] ?? '?'])],
            Activity::Attached => [__(':user attached :file', ['user' => $who, 'file' => $d['file'] ?? '?'])],
            Activity::AttachmentRemoved => [__(':user removed the attachment :file', ['user' => $who, 'file' => $d['file'] ?? '?'])],
            Activity::Updated => [__(':user changed', ['user' => $who]), ...$this->changeLines($d)],
            default => [$who.' · '.$activity->action],
        };
    }

    /** @return list<string> */
    private function changeLines(array $details): array
    {
        $lines = array_map(fn (array $c) => $this->fieldLine($c), $details['fields'] ?? []);

        foreach ($details['rows'] ?? [] as $rows) {
            $table = $rows['label'] ?? '';
            if (! empty($rows['added'])) {
                $lines[] = __('added to :table: :rows', ['table' => $table, 'rows' => implode(', ', $rows['added'])]);
            }
            if (! empty($rows['removed'])) {
                $lines[] = __('removed from :table: :rows', ['table' => $table, 'rows' => implode(', ', $rows['removed'])]);
            }
            foreach ($rows['changed'] ?? [] as $row) {
                foreach ($row['fields'] as $c) {
                    $lines[] = __(':table row :n (:title): :change', [
                        'table' => $table, 'n' => $row['row'], 'title' => $row['title'], 'change' => $this->fieldLine($c),
                    ]);
                }
            }
        }

        return $lines;
    }

    /** @param array{label: string, old: ?string, new: ?string} $c */
    private function fieldLine(array $c): string
    {
        return match (true) {
            $c['old'] === null => __(':field set to “:new”', ['field' => $c['label'], 'new' => $c['new']]),
            $c['new'] === null => __(':field cleared (was “:old”)', ['field' => $c['label'], 'old' => $c['old']]),
            default => __(':field from “:old” to “:new”', ['field' => $c['label'], 'old' => $c['old'], 'new' => $c['new']]),
        };
    }

    private function suffix(array $details, array $keys): string
    {
        $parts = array_filter(array_map(fn ($k) => $details[$k] ?? null, $keys));

        return $parts ? ' ('.implode(', ', $parts).')' : '';
    }
}
