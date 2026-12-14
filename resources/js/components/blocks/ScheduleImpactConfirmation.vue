<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { AlertTriangle } from 'lucide-vue-next';

defineProps<{
  errors: Record<string, string | undefined>;
  processing: boolean;
}>();

const emit = defineEmits<{
  confirm: [];
  cancel: [];
}>();
</script>

<template>
  <div v-if="errors.schedule_warning && errors.schedule_token">
    <input type="hidden" name="schedule_confirmation" :value="errors.schedule_token" />
    <Dialog :open="true" @update:open="(open) => { if (!open && !processing) emit('cancel') }">
      <DialogContent :show-close-button="false">
        <DialogHeader>
          <DialogTitle class="flex items-center gap-2 text-lg font-semibold">
            <AlertTriangle class="size-6 shrink-0 text-amber-600" aria-hidden="true" />
            {{ $t('employees.affected_work_title') }}
          </DialogTitle>
          <DialogDescription class="text-base leading-6 text-blue-gray-700">
            {{ errors.schedule_warning }} {{ $t('employees.affected_work_review') }}
          </DialogDescription>
        </DialogHeader>
        <DialogFooter class="gap-3">
          <Button type="button" variant="outline" :disabled="processing" @click="emit('cancel')">
            {{ $t('layout.cancel') }}
          </Button>
          <Button type="button" :disabled="processing" @click="emit('confirm')">
            {{ $t('employees.save_anyway') }}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  </div>
</template>
