<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Schema\Steps\V2;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

/** Keep document attachmentIndex tied to the order chosen by the sender. */
#[Internal]
final class AddAttachmentPosition implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->alter('attachments', static function (Blueprint $table): void {
            $table->unsignedInteger('position')->nullable();
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->alter('attachments', static function (Blueprint $table): void {
            $table->dropColumn('position');
        });
    }
}
