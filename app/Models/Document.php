<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A record of any metadata-defined doc type. The table and casts come from the
 * DocType at runtime, so one model serves every document type (spec §4.2).
 *
 *     $invoice = Document::for(DocType::named('sales_invoice'))->newQuery()->find(5);
 */
class Document extends Model
{
    protected $guarded = [];

    private ?DocType $docType = null;

    public static function for(DocType $docType): static
    {
        return (new static)->bindDocType($docType);
    }

    public function bindDocType(DocType $docType): static
    {
        $this->docType = $docType;
        $this->setTable($docType->table_name);
        $this->mergeCasts($docType->casts());

        return $this;
    }

    public function docType(): DocType
    {
        return $this->docType ?? throw new \LogicException('Document has no doc type; create it with Document::for().');
    }

    public function title(): string
    {
        $column = $this->docType()->titleColumn();

        return (string) ($this->getAttribute($column) ?? $this->getKey());
    }

    /** Keeps the doc type (table and casts) on every instance Eloquent creates from this one. */
    public function newInstance($attributes = [], $exists = false): static
    {
        $model = new static;
        $model->exists = $exists;
        $model->setConnection($this->getConnectionName());
        $model->docType = $this->docType;
        $model->setTable($this->getTable());
        // The same casts, not worked out again from the fields for every row of a list.
        $model->casts = $this->casts;
        $model->fill((array) $attributes);

        return $model;
    }
}
