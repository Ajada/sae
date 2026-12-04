import {
  PhBellRinging,
  PhBuildingOffice,
  PhCalendarCheck,
  PhChartBar,
  PhFileDoc,
  PhGearSix,
  PhHouse,
  PhKey,
  PhShieldCheck,
} from '@phosphor-icons/vue'

export const navigation = [
  {
    label: 'Principal',
    items: [
      {
        label: 'Dashboard',
        name: 'dashboard',
        icon: PhHouse,
      },
    ],
  },

  {
    label: 'Gestão',
    items: [
      {
        label: 'EMPRESAS',
        name: 'managed-companies',
        icon: PhBuildingOffice,
      },
      {
        label: 'ASOs',
        name: 'aso-monitoring',
        icon: PhFileDoc,
      },
      {
        label: 'Vencimentos',
        name: 'reminders.index',
        icon: PhCalendarCheck,
        disabled: true,
      },
      {
        label: 'Recorrências',
        name: 'recurring.index',
        icon: PhBellRinging,
        disabled: true,
      },
    ],
  },

  {
    label: 'Administração',
    items: [
      {
        label: 'Certificados',
        name: 'credentials',
        icon: PhShieldCheck,
      },
      {
        label: 'Provedores',
        name: 'providers.index',
        icon: PhGearSix,
        disabled: true,
      },
      {
        label: 'API Clients',
        name: 'api-clients.index',
        icon: PhKey,
        disabled: true,
      },
      {
        label: 'Relatórios',
        name: 'reports.index',
        icon: PhChartBar,
        disabled: true,
      },
    ],
  },
]