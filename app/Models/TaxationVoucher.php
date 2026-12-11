<?php

declare(strict_types=1);

namespace App\Models;

use App\Tenancy\BelongsToFirm;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A scanned voucher or receipt kept as proof of a disbursement. The file lives on a private disk under a random name.
 *
 * @property string $id
 * @property string $firm_id
 * @property string $taxation_id
 * @property string|null $item_id
 * @property string|null $description
 * @property string $file_name
 * @property string $mime
 * @property int $size
 * @property string $path
 * @property int|null $uploaded_by
 */
final class TaxationVoucher extends Model
{
    use BelongsToFirm, HasUuids;

    protected $fillable = ['taxation_id', 'item_id', 'description', 'file_name', 'mime', 'size', 'path', 'uploaded_by'];

    /** @return BelongsTo<Taxation, $this> */
    public function taxation(): BelongsTo
    {
        return $this->belongsTo(Taxation::class);
    }

    /** @return BelongsTo<User, $this> */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    protected function casts(): array
    {
        return ['size' => 'integer'];
    }
}