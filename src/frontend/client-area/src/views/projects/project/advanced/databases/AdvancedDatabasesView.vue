<template>
  <DatabasesView
    :import-sql-folder="importSqlFolder"
    :instance-id="instance.id"
    :service="service"
    variant="project"
  />
</template>

<script lang="ts" setup>
  // The frame of the Databases screen in the project Advanced tab. `service` comes from
  // the instance alone, without a request; the screen is the shared `DatabasesView` in the `project` variant.
  import type { InstanceResource } from '@/entities/project/instance-resource'
  import { computed } from 'vue'
  import DatabasesView from '@/views/hosting/databases/DatabasesView.vue'
  import { buildInstanceHostingService } from '@/views/projects/project/advanced/hosting-context/instance-hosting-context'
  import { canTransferDatabase } from '@/views/projects/project/wp-database-gate'
  import { databaseTransferFolder } from '@/entities/wordpress/wp-database-transfer'
  import { projectHostingSections } from '@/shared/session/home-access'
  import { useSessionStore } from '@/shared/session/session.store'

  const props = defineProps<{
    instance: InstanceResource
  }>()

  const service = computed(() => buildInstanceHostingService(props.instance))

  // The SQL import is a WordPress tool on PHP hosting and moves its file through the file manager and the main domain folder
  // (`canTransferDatabase`). The folder goes down to the screen; null hides the import.
  const session = useSessionStore()
  const importSqlFolder = computed(() => (canTransferDatabase(props.instance, projectHostingSections(session.home))
    ? databaseTransferFolder(props.instance.domain)
    : null))
</script>
