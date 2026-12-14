<script setup lang="ts">
import { computed } from 'vue'

const props = defineProps({
  modelValue: { type: Date, required: true },
})

const emit = defineEmits<{ 'select-day': [day: Date] }>()

const selected = computed(() => props.modelValue)

const weekStart = computed(() => {
  const d = new Date(selected.value)
  const day = d.getDay() === 0 ? 7 : d.getDay()
  d.setDate(d.getDate() - (day - 1))
  return d
})

const weekDays = computed(() => {
  const start = new Date(weekStart.value)
  return Array.from({ length: 7 }, (_, i) => {
    const d = new Date(start)
    d.setDate(start.getDate() + i)
    return d
  })
})

function changeWeek(offset: number) {
  const nextDay = new Date(selected.value)
  nextDay.setDate(nextDay.getDate() + offset * 7)
  emit('select-day', nextDay)
}

function formatDay(d: Date) {
  return d.getDate()
}

function formatWeekday(d: Date) {
  return ['Lu','Ma','Mi','Ju','Vi','Sa','Do'][d.getDay() === 0 ? 6 : d.getDay() - 1]
}
</script>

<template>
  <div class="space-y-4">
    <div class="flex justify-between items-center">
      <button @click="changeWeek(-1)">‹</button>

      <div class="font-semibold">
        {{ selected.toLocaleDateString('es-ES', {
          month:'long',
          year:'numeric'
        }) }}
        –
        Semana del {{ weekDays[0].getDate() }} al {{ weekDays[6].getDate() }}
      </div>

      <button @click="changeWeek(1)">›</button>
    </div>

    <div class="flex justify-between space-x-1">
      <div
        v-for="day in weekDays"
        :key="day.toISOString()"
        @click="emit('select-day', day)"
        class="rounded-md py-2 cursor-pointer text-center border flex flex-col items-center flex-1"
      >
        <div>{{ formatWeekday(day) }}</div>
        <div class="font-bold rounded-full w-6 h-6" :class="{
          'bg-blue-600 text-white border-blue-600': day.toDateString() === selected.toDateString(),
          'bg-gray-100 text-gray-700 border-gray-300': day.toDateString() !== selected.toDateString(),
        }">{{ formatDay(day) }}</div>
      </div>
    </div>
  </div>
</template>
