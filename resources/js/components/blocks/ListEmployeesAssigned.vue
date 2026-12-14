<script setup lang="ts">
import { computed } from 'vue';
import { isAfter, parse, startOfToday } from 'date-fns';
import { darken } from '@/lib/utils'
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { useInitials } from '@/composables/useInitials';
import { Button } from '@/components/ui/button';
import { Pencil } from 'lucide-vue-next';
import type { AssignedHourTemplate } from '@/types'

type ListedTemplate = AssignedHourTemplate & { days_names?: string[] | null }

interface Props {
  items: ListedTemplate[]
}

const props = defineProps<Props>()
const emit = defineEmits<{
  (e: 'edit', template: AssignedHourTemplate): void
}>()
const { getInitials } = useInitials();
const periods = ['layout.once', 'layout.weekly', 'layout.biweekly']

function startsLater(item: ListedTemplate) {
  const start = item.date || item.date_start
  const today = startOfToday()
  return start && isAfter(parse(start, 'dd/MM/yyyy', today), today)
}

const groupedEmployees = computed(() => {
  const groups = new Map<string, { service: ListedTemplate['service']; items: ListedTemplate[] }>()
  for (const item of props.items) {
    const group = groups.get(item.service_id)
    if (group) group.items.push(item)
    else groups.set(item.service_id, { service: item.service, items: [item] })
  }
  return Array.from(groups.values())
})

</script>

<template>
  <div class="bg-white">
    <div v-for="group in groupedEmployees" :key="group.service.id">
      <div class="flex justify-start items-start gap-4 px-4 py-3 -mx-4 md:mx-0" :style="{ backgroundColor: group.service.color }">
        <span
          v-if="group.service.icon"
          v-html="group.service.icon"
          class="
            inline-block
            [&_svg]:w-7
            [&_svg]:h-7
            [&_path]:![stroke:var(--icon-color)]
          "
          :style="{ '--icon-color': darken(group.service.color, 25) }"
        ></span>
        <h3 class="text-lg leading-7 text-blue-gray-900 m-0 text-center lg:text-left">
          <span class="font-semibold">{{ $t('clients.service_label') }}: </span>{{ group.service.name }}
        </h3>
      </div>

      <div
        v-for="item in group.items"
        :key="item.id"
        class="border-b border-gray-200 px-0 lg:px-4 py-4 hover:bg-gray-50 transition-colors last:border-b-0"
      >
        <div class="grid gap-3 text-sm text-blue-gray-800 lg:grid-cols-[1fr_1.5fr_1fr_auto] lg:items-center lg:gap-4">
          <div class="flex min-w-0 items-center gap-3">
            <Avatar class="h-8 w-8 overflow-hidden rounded-full lg:h-10 lg:w-10">
              <AvatarImage v-if="item.employee?.user?.avatar" :src="item.employee.user.avatar" />
              <AvatarFallback v-else class="rounded-full bg-blue-gray-100 text-xs font-bold text-black">
                {{ getInitials(item.employee?.user?.name) }}
              </AvatarFallback>
            </Avatar>
            <div class="min-w-0">
              <p class="truncate font-medium">{{ item.employee?.user?.name ?? $t('clients.employee_unavailable') }}</p>
              <p v-if="item.employee?.user?.is_active === false" class="font-medium text-amber-700">{{ $t('clients.inactive_employee') }}</p>
            </div>
          </div>
          <div>
            <div class="flex flex-wrap items-center gap-2 font-medium">
              {{ $t(periods[Number(item.recurrency)]) }} · {{ item.time_start }} – {{ item.time_end }}
              <span v-if="startsLater(item)" class="rounded bg-blue-50 px-2 py-0.5 text-xs text-blue-700">
                {{ $t('clients.future_schedule') }}
              </span>
            </div>
            <p v-if="item.days_names?.length">{{ item.days_names.join(', ') }}</p>
            <p v-if="item.date">{{ item.date }}</p>
            <p v-else class="text-blue-gray-600">
              {{ item.date_start || $t('clients.no_start_date') }} – {{ item.date_end || $t('clients.no_end_date') }}
            </p>
          </div>
          <div class="min-w-0">
            <p class="truncate">{{ item.employee?.phone }}</p>
            <p class="truncate">{{ item.employee?.user?.email }}</p>
          </div>
          <Button type="button" class="justify-self-start" size="sm" variant="outline" @click="emit('edit', item)">
            <Pencil class="size-4" />
            {{ $t('layout.edit') }}
          </Button>
        </div>
      </div>
    </div>
  </div>
</template>
