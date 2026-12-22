import { Layers } from 'lucide-react';
import {
  Badge,
  Card,
  CardContent,
  CardDescription,
  CardHeader,
  CardTitle,
  EmptyState,
  PageHeader,
} from '../components/ui';

export default function ModulePlaceholderPage({
  title,
  description,
  phaseLabel = 'Planned Module',
  icon: Icon = Layers,
  plannedFeatures = [],
}) {
  return (
    <div className="space-y-6">
      <PageHeader
        title={title}
        description={description}
        actions={<Badge variant="info">{phaseLabel}</Badge>}
      />

      <EmptyState
        icon={Icon}
        title={`${title} module is scheduled for an upcoming phase`}
        description="The navigation route, layout shell, and reusable UI primitives are ready. Business logic and database operations will be connected in its dedicated phase."
      />

      {plannedFeatures.length > 0 && (
        <Card>
          <CardHeader>
            <div>
              <CardTitle>Planned Scope</CardTitle>
              <CardDescription>
                Capabilities scoped for this module
              </CardDescription>
            </div>
          </CardHeader>
          <CardContent>
            <ul className="grid gap-2 text-sm text-[var(--text-secondary)] sm:grid-cols-2">
              {plannedFeatures.map((item) => (
                <li key={item} className="flex items-center gap-2">
                  <span className="h-1.5 w-1.5 rounded-full bg-[var(--accent)]" />
                  <span>{item}</span>
                </li>
              ))}
            </ul>
          </CardContent>
        </Card>
      )}
    </div>
  );
}
